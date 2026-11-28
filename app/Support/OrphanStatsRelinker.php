<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

final class OrphanStatsRelinker
{
    private const REMOVED_PLAYER_NORMALIZED = 'jogador removido';

    public static function normalizeName(?string $name): string
    {
        if ($name === null)
        {
            return '';
        }

        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($collapsed === '')
        {
            return '';
        }

        $ascii = Str::ascii(mb_strtolower($collapsed, 'UTF-8'));

        return strtolower(trim((string) preg_replace('/\s+/', ' ', $ascii)));
    }

    public static function ensureLogTable(): void
    {
        if (Schema::hasTable('player_relinks'))
        {
            return;
        }

        Schema::create('player_relinks', function (Blueprint $table): void {
            $table->id();
            $table->string('table_name', 32);
            $table->unsignedBigInteger('row_id');
            $table->string('column_name', 32);
            $table->unsignedBigInteger('player_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['table_name', 'row_id', 'column_name']);
            $table->index(['player_id']);
        });
    }

    /**
     * @return array<string, int>
     */
    public static function uniquePlayerMapForUser(int $userId): array
    {
        $maps = self::uniquePlayerMapForUsers([$userId]);

        return $maps[$userId] ?? [];
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array<string, int>>
     */
    public static function uniquePlayerMapForUsers(array $userIds): array
    {
        $uniqueUserIds = array_values(array_unique($userIds));
        if ($uniqueUserIds === [] || ! Schema::hasTable('players'))
        {
            return [];
        }

        /** @var array<int, array<string, list<int>>> $candidatesByUser */
        $candidatesByUser = [];
        foreach ($uniqueUserIds as $uid)
        {
            $candidatesByUser[$uid] = [];
        }

        $players = DB::table('players')
            ->whereIn('user_id', $uniqueUserIds)
            ->orderBy('id')
            ->get(['id', 'user_id', 'name']);

        foreach ($players as $player)
        {
            $userId = (int) $player->user_id;
            $normalized = self::normalizeName(is_string($player->name) ? $player->name : null);

            if ($normalized === '' || $normalized === self::REMOVED_PLAYER_NORMALIZED)
            {
                continue;
            }

            $candidatesByUser[$userId][$normalized][] = (int) $player->id;
        }

        /** @var array<int, array<string, int>> $uniqueByUser */
        $uniqueByUser = [];
        foreach ($candidatesByUser as $userId => $byNormalizedName)
        {
            $uniqueByUser[$userId] = [];
            foreach ($byNormalizedName as $normalized => $ids)
            {
                if (count($ids) === 1)
                {
                    $uniqueByUser[$userId][$normalized] = $ids[0];
                }
            }
        }

        return $uniqueByUser;
    }

    public static function run(int $chunkSize = 100): int
    {
        if (! Schema::hasTable('players'))
        {
            return 0;
        }

        self::ensureLogTable();

        /** @var array<int, array<string, int>> $userMaps */
        $userMaps = [];
        $relinkedTotal = 0;

        if (Schema::hasTable('goals'))
        {
            DB::table('goals')
                ->select(['id', 'user_id', 'scorer_id', 'scorer_name', 'assist_id', 'assist_name'])
                ->where(function ($query): void {
                    $query->whereNull('scorer_id')
                        ->orWhere(function ($q): void {
                            $q->whereNull('assist_id')->whereNotNull('assist_name');
                        });
                })
                ->orderBy('id')
                ->chunkById($chunkSize, function (Collection $goals) use (&$userMaps, &$relinkedTotal): void {
                    $relinkedTotal += self::processGoalsChunk($goals, $userMaps);
                });
        }

        if (Schema::hasTable('match_players'))
        {
            DB::table('match_players')
                ->select(['id', 'match_id', 'user_id', 'player_id', 'player_name'])
                ->whereNull('player_id')
                ->orderBy('id')
                ->chunkById($chunkSize, function (Collection $matchPlayers) use (&$userMaps, &$relinkedTotal): void {
                    $relinkedTotal += self::processMatchPlayersChunk($matchPlayers, $userMaps);
                });
        }

        return $relinkedTotal;
    }

    public static function rollback(int $chunkSize = 100): int
    {
        if (! Schema::hasTable('player_relinks'))
        {
            return 0;
        }

        $revertedTotal = 0;

        DB::table('player_relinks')
            ->orderBy('id')
            ->chunkById($chunkSize, function (Collection $logs) use (&$revertedTotal): void {
                if ($logs->isEmpty())
                {
                    return;
                }

                $processedLogIds = [];

                foreach ($logs as $log)
                {
                    $processedLogIds[] = (int) $log->id;
                    $tableName = (string) $log->table_name;
                    $columnName = (string) $log->column_name;
                    $rowId = (int) $log->row_id;
                    $playerId = (int) $log->player_id;

                    $isValidTarget = ($tableName === 'goals' && in_array($columnName, ['scorer_id', 'assist_id'], true))
                        || ($tableName === 'match_players' && $columnName === 'player_id');

                    if (! $isValidTarget || ! Schema::hasTable($tableName))
                    {
                        continue;
                    }

                    $revertedTotal += DB::table($tableName)
                        ->where('id', $rowId)
                        ->where($columnName, $playerId)
                        ->update([$columnName => null]);
                }

                DB::table('player_relinks')->whereIn('id', $processedLogIds)->delete();
            });

        return $revertedTotal;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @param  array<int, array<string, int>>  $userMaps
     */
    private static function warmUserMaps(Collection $rows, array &$userMaps): void
    {
        $missingUserIds = [];
        foreach ($rows as $row)
        {
            $userId = (int) $row->user_id;
            if (! array_key_exists($userId, $userMaps))
            {
                $missingUserIds[] = $userId;
            }
        }

        if ($missingUserIds === [])
        {
            return;
        }

        $loaded = self::uniquePlayerMapForUsers($missingUserIds);
        foreach ($loaded as $userId => $map)
        {
            $userMaps[$userId] = $map;
        }
    }

    /**
     * @param  Collection<int, stdClass>  $goals
     * @param  array<int, array<string, int>>  $userMaps
     */
    private static function processGoalsChunk(Collection $goals, array &$userMaps): int
    {
        if ($goals->isEmpty())
        {
            return 0;
        }

        self::warmUserMaps($goals, $userMaps);

        $now = now();
        $relinked = 0;
        $logsToInsert = [];

        foreach ($goals as $goal)
        {
            $goalId = (int) $goal->id;
            $userId = (int) $goal->user_id;
            $userMap = $userMaps[$userId] ?? [];

            if ($userMap === [])
            {
                continue;
            }

            if ($goal->scorer_id === null)
            {
                $normalizedScorer = self::normalizeName(is_string($goal->scorer_name) ? $goal->scorer_name : null);
                $scorerPlayerId = $normalizedScorer !== '' ? ($userMap[$normalizedScorer] ?? null) : null;

                if ($scorerPlayerId !== null)
                {
                    $updated = DB::table('goals')
                        ->where('id', $goalId)
                        ->whereNull('scorer_id')
                        ->update(['scorer_id' => $scorerPlayerId]);

                    if ($updated > 0)
                    {
                        $relinked++;
                        $logsToInsert[] = [
                            'table_name' => 'goals',
                            'row_id' => $goalId,
                            'column_name' => 'scorer_id',
                            'player_id' => $scorerPlayerId,
                            'created_at' => $now,
                        ];
                    }
                }
            }

            if ($goal->assist_id === null && $goal->assist_name !== null)
            {
                $normalizedAssist = self::normalizeName(is_string($goal->assist_name) ? $goal->assist_name : null);
                $assistPlayerId = $normalizedAssist !== '' ? ($userMap[$normalizedAssist] ?? null) : null;

                if ($assistPlayerId !== null)
                {
                    $updated = DB::table('goals')
                        ->where('id', $goalId)
                        ->whereNull('assist_id')
                        ->update(['assist_id' => $assistPlayerId]);

                    if ($updated > 0)
                    {
                        $relinked++;
                        $logsToInsert[] = [
                            'table_name' => 'goals',
                            'row_id' => $goalId,
                            'column_name' => 'assist_id',
                            'player_id' => $assistPlayerId,
                            'created_at' => $now,
                        ];
                    }
                }
            }
        }

        if ($logsToInsert !== [])
        {
            DB::table('player_relinks')->insertOrIgnore($logsToInsert);
        }

        return $relinked;
    }

    /**
     * @param  Collection<int, stdClass>  $matchPlayers
     * @param  array<int, array<string, int>>  $userMaps
     */
    private static function processMatchPlayersChunk(Collection $matchPlayers, array &$userMaps): int
    {
        if ($matchPlayers->isEmpty())
        {
            return 0;
        }

        self::warmUserMaps($matchPlayers, $userMaps);

        $matchIds = [];
        foreach ($matchPlayers as $mp)
        {
            $matchIds[] = (int) $mp->match_id;
        }
        $uniqueMatchIds = array_values(array_unique($matchIds));

        /** @var array<int, array<int, true>> $existingInMatch */
        $existingInMatch = [];
        if ($uniqueMatchIds !== [])
        {
            $existingRows = DB::table('match_players')
                ->whereIn('match_id', $uniqueMatchIds)
                ->whereNotNull('player_id')
                ->get(['match_id', 'player_id']);

            foreach ($existingRows as $existing)
            {
                $existingInMatch[(int) $existing->match_id][(int) $existing->player_id] = true;
            }
        }

        $now = now();
        $relinked = 0;
        $logsToInsert = [];

        foreach ($matchPlayers as $mp)
        {
            $mpId = (int) $mp->id;
            $matchId = (int) $mp->match_id;
            $userId = (int) $mp->user_id;
            $userMap = $userMaps[$userId] ?? [];

            if ($userMap === [])
            {
                continue;
            }

            $normalizedName = self::normalizeName(is_string($mp->player_name) ? $mp->player_name : null);
            $targetPlayerId = $normalizedName !== '' ? ($userMap[$normalizedName] ?? null) : null;

            if ($targetPlayerId === null)
            {
                continue;
            }

            if (isset($existingInMatch[$matchId][$targetPlayerId]))
            {
                continue;
            }

            $updated = DB::table('match_players')
                ->where('id', $mpId)
                ->whereNull('player_id')
                ->update(['player_id' => $targetPlayerId]);

            if ($updated > 0)
            {
                $existingInMatch[$matchId][$targetPlayerId] = true;
                $relinked++;
                $logsToInsert[] = [
                    'table_name' => 'match_players',
                    'row_id' => $mpId,
                    'column_name' => 'player_id',
                    'player_id' => $targetPlayerId,
                    'created_at' => $now,
                ];
            }
        }

        if ($logsToInsert !== [])
        {
            DB::table('player_relinks')->insertOrIgnore($logsToInsert);
        }

        return $relinked;
    }
}
