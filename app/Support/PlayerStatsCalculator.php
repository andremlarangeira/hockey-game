<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class PlayerStatsCalculator
{
    /** @return array{key: string, year: int|null, month: string|null, from: string|null, to: string|null, label: string, utc_from: string|null, utc_to: string|null} */
    public function allPeriod(): array
    {
        return [
            'key' => 'all',
            'year' => null,
            'month' => null,
            'from' => null,
            'to' => null,
            'label' => 'Tudo',
            'utc_from' => null,
            'utc_to' => null,
        ];
    }

    /** @param array{utc_from: string|null, utc_to: string|null} $period */
    public function applyPeriod(Builder $query, array $period, string $table = 'matches'): Builder
    {
        if ($period['utc_from'] !== null && $period['utc_to'] !== null)
        {
            $expression = match ($table)
            {
                'matches' => 'coalesce(matches.finished_at, matches.started_at, matches.created_at)',
                'stat_matches' => 'coalesce(stat_matches.finished_at, stat_matches.started_at, stat_matches.created_at)',
                default => throw new \InvalidArgumentException('Tabela de partidas inválida.'),
            };
            $query->whereBetween(DB::raw($expression), [$period['utc_from'], $period['utc_to']]);
        }

        return $query;
    }

    /** @param array{utc_from: string|null, utc_to: string|null} $period */
    public function goalCounts(int $userId, string $column, array $period, ?int $playerId = null): Builder
    {
        if ($column === 'scorer_id')
        {
            $query = DB::table('goals')->selectRaw('goals.scorer_id as player_id, count(*) as total')->whereNotNull('goals.scorer_id');
        }
        else
        {
            $query = DB::table('goals')->selectRaw('goals.assist_id as player_id, count(*) as total')->whereNotNull('goals.assist_id');
        }
        $query->where('goals.user_id', $userId);
        if ($period['utc_from'] !== null)
        {
            $query->join('matches as stat_matches', 'stat_matches.id', '=', 'goals.match_id')->where('stat_matches.user_id', $userId);
            $this->applyPeriod($query, $period, 'stat_matches');
        }
        if ($playerId !== null)
        {
            $query->where($column === 'scorer_id' ? 'goals.scorer_id' : 'goals.assist_id', $playerId);
        }

        return $query->groupBy($column === 'scorer_id' ? 'goals.scorer_id' : 'goals.assist_id');
    }

    /** @param array{utc_from: string|null, utc_to: string|null} $period */
    public function appearanceCounts(int $userId, array $period, ?int $playerId = null): Builder
    {
        $query = DB::table('match_players')
            ->selectRaw('match_players.player_id, count(*) as total')->where('match_players.user_id', $userId)
            ->where('match_players.present', true)->whereNotNull('match_players.player_id');
        if ($period['utc_from'] !== null)
        {
            $query->join('matches as stat_matches', 'stat_matches.id', '=', 'match_players.match_id')->where('stat_matches.user_id', $userId);
            $this->applyPeriod($query, $period, 'stat_matches');
        }
        if ($playerId !== null)
        {
            $query->where('match_players.player_id', $playerId);
        }

        return $query->groupBy('match_players.player_id');
    }

    /**
     * @param  array{utc_from: string|null, utc_to: string|null}  $period
     * @return array{goals: int, assists: int, points: int, games: int}
     */
    public function playerTotals(int $userId, int $playerId, array $period): array
    {
        $goals = $this->extractTotal($this->goalCounts($userId, 'scorer_id', $period, $playerId));
        $assists = $this->extractTotal($this->goalCounts($userId, 'assist_id', $period, $playerId));
        $games = $this->extractTotal($this->appearanceCounts($userId, $period, $playerId));

        return ['goals' => $goals, 'assists' => $assists, 'points' => $goals + $assists, 'games' => $games];
    }

    /**
     * @param  array{utc_from: string|null, utc_to: string|null}  $period
     * @return array{percentage: float, last_match_at: string|null}
     */
    public function playerAttendance(int $userId, int $playerId, array $period): array
    {
        $matches = DB::table('matches')->where('user_id', $userId);
        $this->applyPeriod($matches, $period);
        $total = (int) $matches->count();
        $games = $this->extractTotal($this->appearanceCounts($userId, $period, $playerId));
        $last = DB::table('match_players')->join('matches', 'matches.id', '=', 'match_players.match_id')
            ->where('match_players.user_id', $userId)->where('match_players.player_id', $playerId)->where('match_players.present', true)
            ->where('matches.user_id', $userId)->selectRaw('max(coalesce(matches.finished_at, matches.started_at, matches.created_at)) as last_played_at');
        $this->applyPeriod($last, $period);
        $date = $last->value('last_played_at');

        return [
            'percentage' => $total > 0 ? round(($games / $total) * 100, 1) : 0.0,
            'last_match_at' => $date ? CarbonImmutable::parse($date)->timezone($this->displayTimezone())->format('d/m/Y H:i') : null,
        ];
    }

    private function extractTotal(Builder $query): int
    {
        /** @var object{total?: int|numeric-string}|null $row */
        $row = $query->first();

        return isset($row->total) ? (int) $row->total : 0;
    }

    /**
     * @param  array{utc_from: string|null, utc_to: string|null}|null  $period
     * @return array{goals: int, assists: int, points: int, games: int, points_per_game: float|null, frequency: float, last_match_at: string|null}
     */
    public function playerCardStats(int $userId, int $playerId, ?array $period = null): array
    {
        $resolvedPeriod = $period ?? $this->allPeriod();
        $totals = $this->playerTotals($userId, $playerId, $resolvedPeriod);
        $attendance = $this->playerAttendance($userId, $playerId, $resolvedPeriod);

        return [
            ...$totals,
            'points_per_game' => $totals['games'] > 0 ? round($totals['points'] / $totals['games'], 2) : null,
            'frequency' => $attendance['percentage'],
            'last_match_at' => $attendance['last_match_at'],
        ];
    }

    public function displayTimezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }
}
