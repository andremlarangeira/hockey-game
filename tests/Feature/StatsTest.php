<?php

use App\Models\Goal;
use App\Models\HockeyMatch;
use App\Models\MatchPlayer;
use App\Models\Player;
use App\Support\MatchPlayersBackfill;
use App\Support\OrphanStatsRelinker;
use App\Support\PlayerStatsCalculator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../matchHelpers.php';

/** @param array<mixed> $value */
function assertPlayerPublicPropsHaveNoPrivateData(array $value): void
{
    $forbidden = [
        'id',
        'user_id',
        'email',
        'password',
        'client_uuid',
        'public_token',
        'public_enabled_at',
        'settings',
        'photo_path',
        'logo_path',
        'present',
        'presence_changed_at',
        'archived_at',
        'created_at',
        'updated_at',
    ];

    foreach ($value as $key => $item)
    {
        expect($forbidden)->not->toContain((string) $key);

        if (is_array($item))
        {
            assertPlayerPublicPropsHaveNoPrivateData($item);
        }
    }
}

test('estatísticas somam gols e assistências e ordenam por pontos, gols, assistências e nome', function () {
    [$team, $first] = $this->teamWithPlayer();
    $first->update(['name' => 'Ana']);
    $second = Player::factory()->for($team)->create(['name' => 'Bia', 'jersey_number' => 11]);
    $third = Player::factory()->for($team)->create(['name' => 'Caio', 'jersey_number' => 12]);

    $this->actingAs($team)->post('/partidas', matchPayload($team, $first, $second));
    $match = HockeyMatch::withoutGlobalScopes()->firstOrFail();

    foreach ([
        [$first->id, null],
        [$second->id, null],
        [$third->id, $second->id],
        [$third->id, $second->id],
        [$third->id, $second->id],
    ] as [$scorerId, $assistId])
    {
        $scorer = Player::withoutGlobalScopes()->findOrFail($scorerId);
        $assist = $assistId ? Player::withoutGlobalScopes()->findOrFail($assistId) : null;
        Goal::withoutGlobalScopes()->create([
            'user_id' => $team->id,
            'match_id' => $match->id,
            'team' => 'home',
            'scorer_id' => $scorer->id,
            'assist_id' => $assist?->id,
            'scorer_name' => $scorer->name,
            'assist_name' => $assist?->name,
            'period' => 1,
            'elapsed_seconds' => 30,
            'remaining_seconds' => 570,
            'recorded_at' => now(),
        ]);
    }

    $players = collect($this->get('/estatisticas')->assertOk()->viewData('page')['props']['players']);
    $playersById = $players->keyBy('id');

    expect($players->pluck('id')->take(3)->all())->toBe([$second->id, $third->id, $first->id])
        ->and($playersById[$second->id]['points'])->toBe(4)
        ->and($playersById[$second->id]['goals'])->toBe(1)
        ->and($playersById[$second->id]['assists'])->toBe(3)
        ->and($playersById[$third->id]['points'])->toBe(3)
        ->and($playersById[$third->id]['goals'])->toBe(3)
        ->and($playersById[$first->id]['points'])->toBe(2)
        ->and($playersById[$first->id]['goals'])->toBe(2);

    foreach ([$first->id, $second->id, $third->id] as $playerId)
    {
        expect($playersById[$playerId]['points'])->toBe($playersById[$playerId]['goals'] + $playersById[$playerId]['assists']);
    }
});

test('desempata estatísticas com mesmos pontos por gols, assistências e nome em ordem alfabética', function () {
    [$team, $carlos] = $this->teamWithPlayer();
    $carlos->update(['name' => 'Carlos', 'jersey_number' => 10]);
    $bruno = Player::factory()->for($team)->create(['name' => 'Bruno', 'jersey_number' => 11]);
    $diego = Player::factory()->for($team)->create(['name' => 'Diego', 'jersey_number' => 12]);
    $eduardo = Player::factory()->for($team)->create(['name' => 'Eduardo', 'jersey_number' => 13]);

    $this->actingAs($team)->post('/partidas', matchPayload($team, $carlos, $bruno));
    $match = HockeyMatch::withoutGlobalScopes()->firstOrFail();
    Goal::withoutGlobalScopes()->where('match_id', $match->id)->delete();

    // Todos ficam com 2 pontos:
    // - Diego: 2 gols, 0 assistências (2 pts -> 1º pelo critério de mais gols)
    // - Bruno: 1 gol, 1 assistência (2 pts -> 2º por gols=1 e nome 'Bruno' antes de 'Carlos')
    // - Carlos: 1 gol, 1 assistência (2 pts -> 3º por gols=1 e nome 'Carlos')
    // - Eduardo: 0 gols, 2 assistências (2 pts -> 4º por 0 gols e 2 assistências)
    foreach ([
        [$diego, $eduardo],
        [$diego, $eduardo],
        [$bruno, $carlos],
        [$carlos, $bruno],
    ] as [$scorer, $assist])
    {
        Goal::withoutGlobalScopes()->create([
            'user_id' => $team->id,
            'match_id' => $match->id,
            'team' => 'home',
            'scorer_id' => $scorer->id,
            'assist_id' => $assist->id,
            'scorer_name' => $scorer->name,
            'assist_name' => $assist->name,
            'period' => 1,
            'elapsed_seconds' => 30,
            'remaining_seconds' => 570,
            'recorded_at' => now(),
        ]);
    }

    $players = collect($this->get('/estatisticas')->assertOk()->viewData('page')['props']['players']);

    expect($players->pluck('id')->take(4)->all())->toBe([
        $diego->id,
        $bruno->id,
        $carlos->id,
        $eduardo->id,
    ]);
});

test('caracterização: estatísticas agregam jogos, gols, assistências, pontos, jogadores arquivados, jogadores removidos e isolamento entre usuários', function () {
    [$team, $ana] = $this->teamWithPlayer();
    $ana->update(['name' => 'Ana', 'jersey_number' => 10, 'level' => 4.5, 'present' => true]);
    $bia = Player::factory()->for($team)->create(['name' => 'Bia', 'jersey_number' => 11, 'level' => 4.0, 'present' => true]);
    $archived = Player::factory()->for($team)->create(['name' => 'Veterano', 'jersey_number' => 99, 'level' => 3.5, 'present' => true]);
    $bench = Player::factory()->for($team)->create(['name' => 'Sem Jogo', 'jersey_number' => 50, 'level' => 2.0, 'present' => false]);

    // Partida 1: Ana (2 gols, 1 assist), Bia (1 gol, 2 assists), Veterano (0 gols, 0 assists, mas jogou)
    $snake = fn (Player $p): array => [
        'id' => $p->id,
        'name' => $p->name,
        'jersey_number' => $p->jersey_number,
        'level' => (float) $p->level,
        'photo_url' => null,
    ];

    $match1Payload = [
        'started_at' => now()->subHour()->toISOString(),
        'finished_at' => now()->subMinutes(40)->toISOString(),
        'home_score' => 2,
        'away_score' => 1,
        'settings' => ['minutes' => 10, 'periods' => 2, 'rest_seconds' => 120, 'countdown_seconds' => 5],
        'roster' => [
            'home' => ['name' => 'Verdes', 'color' => '#166534', 'players' => [$snake($ana), $snake($bia)]],
            'away' => ['name' => 'Azuis', 'color' => '#2563eb', 'players' => [$snake($archived)]],
        ],
        'timeline' => [
            ['at' => now()->subHour()->toISOString(), 'type' => 'start', 'period' => 1, 'elapsed_seconds' => 0],
            ['at' => now()->subMinutes(40)->toISOString(), 'type' => 'finish', 'period' => 2, 'elapsed_seconds' => 600],
        ],
        'goals' => [
            [
                'id' => 'g1',
                'team' => 'home',
                'scorer_id' => $ana->id,
                'scorer_name' => $ana->name,
                'assist_id' => $bia->id,
                'assist_name' => $bia->name,
                'period' => 1,
                'elapsed_seconds' => 30,
                'remaining_seconds' => 570,
                'recorded_at' => now()->subMinutes(55)->toISOString(),
            ],
            [
                'id' => 'g2',
                'team' => 'home',
                'scorer_id' => $bia->id,
                'scorer_name' => $bia->name,
                'assist_id' => $ana->id,
                'assist_name' => $ana->name,
                'period' => 1,
                'elapsed_seconds' => 90,
                'remaining_seconds' => 510,
                'recorded_at' => now()->subMinutes(50)->toISOString(),
            ],
            [
                'id' => 'g3',
                'team' => 'away',
                'scorer_id' => $archived->id,
                'scorer_name' => $archived->name,
                'assist_id' => null,
                'assist_name' => null,
                'period' => 2,
                'elapsed_seconds' => 120,
                'remaining_seconds' => 480,
                'recorded_at' => now()->subMinutes(45)->toISOString(),
            ],
        ],
    ];

    $this->actingAs($team)->post('/partidas', $match1Payload)->assertRedirect();

    // Arquiva o Veterano após a partida 1
    $archived->update(['archived_at' => now(), 'present' => false]);

    // Partida 2: Ana + um jogador já removido do cadastro (id inexistente)
    $removedId = 888888;
    $match2Payload = [
        'started_at' => now()->subMinutes(30)->toISOString(),
        'finished_at' => now()->subMinutes(10)->toISOString(),
        'home_score' => 1,
        'away_score' => 1,
        'settings' => ['minutes' => 10, 'periods' => 2, 'rest_seconds' => 120, 'countdown_seconds' => 5],
        'roster' => [
            'home' => ['name' => 'Verdes', 'color' => '#166534', 'players' => [$snake($ana)]],
            'away' => [
                'name' => 'Azuis',
                'color' => '#2563eb',
                'players' => [
                    ['id' => $removedId, 'name' => 'Lenda Removida', 'jersey_number' => 77, 'level' => 4.0, 'photo_url' => null],
                ],
            ],
        ],
        'timeline' => [
            ['at' => now()->subMinutes(30)->toISOString(), 'type' => 'start', 'period' => 1, 'elapsed_seconds' => 0],
            ['at' => now()->subMinutes(10)->toISOString(), 'type' => 'finish', 'period' => 2, 'elapsed_seconds' => 600],
        ],
        'goals' => [
            [
                'id' => 'g4',
                'team' => 'home',
                'scorer_id' => $ana->id,
                'scorer_name' => $ana->name,
                'assist_id' => null,
                'assist_name' => null,
                'period' => 1,
                'elapsed_seconds' => 40,
                'remaining_seconds' => 560,
                'recorded_at' => now()->subMinutes(25)->toISOString(),
            ],
            [
                'id' => 'g5',
                'team' => 'away',
                'scorer_id' => $removedId,
                'scorer_name' => 'Lenda Removida',
                'assist_id' => null,
                'assist_name' => null,
                'period' => 2,
                'elapsed_seconds' => 200,
                'remaining_seconds' => 400,
                'recorded_at' => now()->subMinutes(15)->toISOString(),
            ],
        ],
    ];

    $this->actingAs($team)->post('/partidas', $match2Payload)->assertRedirect();

    // Outro usuário (isolamento de tenant)
    [$otherTeam, $otherPlayer] = $this->teamWithPlayer();
    $otherPlayer->update(['name' => 'Invasor']);
    $this->actingAs($otherTeam)->post('/partidas', matchPayload($otherTeam, $otherPlayer))->assertRedirect();

    // Consulta estatísticas do time original
    $response = $this->actingAs($team)->get('/estatisticas')->assertOk();
    $players = collect($response->viewData('page')['props']['players']);

    // Não deve conter jogadores de outro usuário
    expect($players->pluck('name')->all())->not->toContain('Invasor')
        ->and($players)->toHaveCount(5);

    // Ordem esperada:
    // 1. Ana: 3 pts (2G, 1A, 2J)
    // 2. Bia: 2 pts (1G, 1A, 1J)
    // 3. Lenda Removida: 1 pt (1G, 0A, 1J)
    // 4. Veterano (arquivado): 1 pt (1G, 0A, 1J)
    // 5. Sem Jogo: 0 pts (0G, 0A, 0J)
    expect($players->pluck('name')->all())->toBe([
        'Ana',
        'Bia',
        'Lenda Removida',
        'Veterano',
        'Sem Jogo',
    ]);

    $anaRow = $players->firstWhere('name', 'Ana');
    expect($anaRow)->toMatchArray([
        'id' => $ana->id,
        'name' => 'Ana',
        'jersey_number' => 10,
        'goals' => 2,
        'assists' => 1,
        'points' => 3,
        'games' => 2,
    ]);

    $biaRow = $players->firstWhere('name', 'Bia');
    expect($biaRow)->toMatchArray([
        'id' => $bia->id,
        'name' => 'Bia',
        'jersey_number' => 11,
        'goals' => 1,
        'assists' => 1,
        'points' => 2,
        'games' => 1,
    ]);

    $archivedRow = $players->firstWhere('name', 'Veterano');
    expect($archivedRow)->toMatchArray([
        'id' => $archived->id,
        'name' => 'Veterano',
        'jersey_number' => 99,
        'goals' => 1,
        'assists' => 0,
        'points' => 1,
        'games' => 1,
    ]);

    $removedRow = $players->firstWhere('name', 'Lenda Removida');
    expect($removedRow)->toHaveKeys(['id', 'name', 'jersey_number', 'level', 'present', 'photo_url', 'goals', 'assists', 'points', 'games'])
        ->and($removedRow['name'])->toBe('Lenda Removida')
        ->and($removedRow['goals'])->toBe(1)
        ->and($removedRow['assists'])->toBe(0)
        ->and($removedRow['points'])->toBe(1)
        ->and($removedRow['games'])->toBe(1)
        ->and($removedRow['present'])->toBeFalse()
        ->and($removedRow['photo_url'])->toBeNull();

    $benchRow = $players->firstWhere('name', 'Sem Jogo');
    expect($benchRow)->toMatchArray([
        'id' => $bench->id,
        'name' => 'Sem Jogo',
        'jersey_number' => 50,
        'goals' => 0,
        'assists' => 0,
        'points' => 0,
        'games' => 0,
    ]);
});

test('estatísticas agregam em SQL via goals e match_players sem carregar a tabela matches', function () {
    [$team, $first] = $this->teamWithPlayer();
    $second = Player::factory()->for($team)->create(['name' => 'Bia', 'jersey_number' => 11]);

    $this->actingAs($team)->post('/partidas', matchPayload($team, $first, $second))->assertRedirect();

    $queriesOnMatches = [];
    DB::listen(function (QueryExecuted $query) use (&$queriesOnMatches): void {
        if (preg_match('/\bfrom\s+["`]?matches["`]?\b/i', $query->sql) === 1)
        {
            $queriesOnMatches[] = $query->sql;
        }
    });

    $this->actingAs($team)->get('/estatisticas')->assertOk();

    expect($queriesOnMatches)->toBeEmpty();
});

test('filtro mensal usa os limites UTC do fuso de exibição e a página do jogador respeita o período', function () {
    [$team, $player] = $this->teamWithPlayer();
    $payload = matchPayload($team, $player);

    $this->actingAs($team)->post('/partidas', $payload)->assertRedirect();
    $janMatch = HockeyMatch::withoutGlobalScopes()->latest('id')->firstOrFail();
    $janMatch->forceFill(['finished_at' => '2026-02-01 02:59:59'])->save(); // 31/01 23:59:59 em São Paulo

    $this->actingAs($team)->post('/partidas', $payload)->assertRedirect();
    $febMatch = HockeyMatch::withoutGlobalScopes()->latest('id')->firstOrFail();
    $febMatch->forceFill(['finished_at' => '2026-02-01 03:00:00'])->save(); // 01/02 00:00:00 em São Paulo

    $response = $this->get('/estatisticas?period=month&month=2026-01')->assertOk();
    $props = $response->viewData('page')['props'];
    $row = collect($props['players'])->firstWhere('id', $player->id);

    expect($props['period']['utc_from'])->toBe('2026-01-01 03:00:00')
        ->and($props['period']['utc_to'])->toBe('2026-02-01 02:59:59')
        ->and($row['games'])->toBe(1)
        ->and($row['goals'])->toBe(1);

    $this->get("/estatisticas/jogadores/{$player->id}?period=month&month=2026-01")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('stats/Player')
            ->where('player.games', 1)
            ->where('matches.data.0.id', $janMatch->id));
});

test('presença calcula frequência e sumidos a partir de match_players no período', function () {
    [$team, $present] = $this->teamWithPlayer();
    $absent = Player::factory()->for($team)->create(['name' => 'Ausente', 'jersey_number' => 82]);
    $payload = matchPayload($team, $present);
    $payload['roster']['home']['players'] = [[
        'id' => $present->id, 'name' => $present->name, 'jersey_number' => $present->jersey_number, 'level' => 3, 'photo_url' => null,
    ]];
    $this->actingAs($team)->post('/partidas', $payload)->assertRedirect();

    $response = $this->get('/estatisticas?aba=presenca')->assertOk();
    $attendance = $response->viewData('page')['props']['attendance'];
    $presentRow = collect($attendance['players'])->firstWhere('id', $present->id);
    $absentRow = collect($attendance['players'])->firstWhere('id', $absent->id);

    expect($attendance['total_games'])->toBe(1)
        ->and($presentRow['games'])->toBe(1)
        ->and($presentRow['percentage'])->toBe(100.0)
        ->and($absentRow['games'])->toBe(0)
        ->and($attendance['missing'][0]['id'])->toBe($absent->id);
});

test('perfil do jogador é isolado por conta', function () {
    [$owner, $player] = $this->teamWithPlayer();
    [$other] = $this->teamWithPlayer();

    $this->actingAs($other)->get("/estatisticas/jogadores/{$player->id}")->assertNotFound();
    $this->actingAs($owner)->get("/estatisticas/jogadores/{$player->id}")->assertOk();
});

test('backfill de match_players popula partidas legadas com jogador ativo, arquivado e removido e é idempotente ao rodar duas vezes', function () {
    [$team, $active] = $this->teamWithPlayer();
    $active->update(['name' => 'Ativo']);
    $archived = Player::factory()->for($team)->create([
        'name' => 'Arquivado',
        'jersey_number' => 25,
        'archived_at' => now(),
        'present' => false,
    ]);

    $this->actingAs($team)->post('/partidas', matchPayload($team, $active, $archived))->assertRedirect();
    $match = HockeyMatch::withoutGlobalScopes()->firstOrFail();

    // Simula partida legada na qual o roster continha também um jogador cujo registro foi removido do banco
    $rawRoster = [
        'home' => [
            'name' => 'Verdes',
            'color' => '#166534',
            'players' => [
                ['id' => $active->id, 'name' => 'Ativo', 'jersey_number' => $active->jersey_number, 'level' => 3.0],
                ['id' => $archived->id, 'name' => 'Arquivado', 'jersey_number' => $archived->jersey_number, 'level' => 3.0],
            ],
        ],
        'away' => [
            'name' => 'Azuis',
            'color' => '#2563eb',
            'players' => [
                ['id' => 777777, 'name' => 'Ex-Jogador Removido', 'jersey_number' => 99, 'level' => 3.5],
            ],
        ],
    ];

    DB::table('matches')->where('id', $match->id)->update([
        'roster' => json_encode($rawRoster, JSON_THROW_ON_ERROR),
    ]);
    DB::table('match_players')->where('match_id', $match->id)->delete();

    expect(MatchPlayer::withoutGlobalScopes()->where('match_id', $match->id)->count())->toBe(0);

    // 1ª execução do backfill (com chunk pequeno para exercitar paginação por chunk)
    $migration = require database_path('migrations/2026_11_28_000004_backfill_match_players_from_matches_roster.php');
    $migration->up();

    $rows = MatchPlayer::withoutGlobalScopes()
        ->where('match_id', $match->id)
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(3);

    $activeRow = $rows->firstWhere('player_id', $active->id);
    expect($activeRow)->not->toBeNull()
        ->and($activeRow->user_id)->toBe($team->id)
        ->and($activeRow->player_name)->toBe('Ativo')
        ->and($activeRow->team)->toBe('home')
        ->and($activeRow->present)->toBeTrue();

    $archivedRow = $rows->firstWhere('player_id', $archived->id);
    expect($archivedRow)->not->toBeNull()
        ->and($archivedRow->user_id)->toBe($team->id)
        ->and($archivedRow->player_name)->toBe('Arquivado')
        ->and($archivedRow->team)->toBe('home')
        ->and($archivedRow->present)->toBeTrue();

    $removedRow = $rows->firstWhere('player_id', null);
    expect($removedRow)->not->toBeNull()
        ->and($removedRow->user_id)->toBe($team->id)
        ->and($removedRow->player_name)->toBe('Ex-Jogador Removido')
        ->and($removedRow->team)->toBe('away')
        ->and($removedRow->present)->toBeTrue();

    // 2ª execução do backfill: idempotente, não duplica nem com player_id nulo
    $insertedSecondRun = MatchPlayersBackfill::run(chunkSize: 1);
    $migration->up();

    expect($insertedSecondRun)->toBe(0)
        ->and(MatchPlayer::withoutGlobalScopes()->where('match_id', $match->id)->count())->toBe(3);

    // down() do backfill não apaga dados da partida
    $migration->down();
    expect(HockeyMatch::withoutGlobalScopes()->find($match->id))->not->toBeNull();
});

test('dono ativa, reutiliza, regenera e desativa o link público do cartão do jogador via redirect e via fetch JSON', function () {
    [$owner, $player] = $this->teamWithPlayer();

    $this->actingAs($owner)
        ->postJson(route('players.public-link.store', $player))
        ->assertOk()
        ->assertJsonPath('enabled', true);

    $player->refresh();
    $firstToken = $player->public_token;
    $firstEnabledAt = $player->public_enabled_at;
    expect($firstToken)->toBeString()->toHaveLength(40)
        ->and($firstEnabledAt)->not->toBeNull();

    // URL presente nas props da página autenticada do jogador
    $this->actingAs($owner)
        ->get(route('stats.players.show', $player))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stats/Player')
            ->where('public_link.enabled', true)
            ->where('public_link.url', route('public.players.show', ['token' => $firstToken])));

    // Reativar reutiliza o mesmo token
    $this->actingAs($owner)
        ->post(route('players.public-link.store', $player))
        ->assertRedirect();
    expect($player->fresh()->public_token)->toBe($firstToken);

    // Regenerar troca o token e invalida o antigo
    $this->actingAs($owner)
        ->post(route('players.public-link.regenerate', $player))
        ->assertRedirect();

    $secondToken = $player->fresh()->public_token;
    expect($secondToken)->toBeString()->toHaveLength(40)->not->toBe($firstToken);

    $this->actingAsGuest();
    $this->get(route('public.players.show', $firstToken))->assertNotFound();
    $this->get(route('public.players.show', $secondToken))->assertOk();

    // Desativar zera token e public_enabled_at
    $this->actingAs($owner)
        ->delete(route('players.public-link.destroy', $player))
        ->assertRedirect();

    $player->refresh();
    expect($player->public_token)->toBeNull()
        ->and($player->public_enabled_at)->toBeNull();

    $this->actingAsGuest();
    $this->get(route('public.players.show', $secondToken))->assertNotFound();
});

test('isolamento do link público do jogador: visitante redireciona para login e outro usuário recebe 404', function () {
    [$owner, $player] = $this->teamWithPlayer();
    [$foreignTeam] = $this->teamWithPlayer();

    foreach (Route::getRoutes() as $route)
    {
        if (str_starts_with((string) $route->getName(), 'public.players.'))
        {
            expect($route->methods())->toBe(['GET', 'HEAD']);
        }
    }

    $this->actingAsGuest();
    $this->get('/p/jogadores/'.str_repeat('z', 40))->assertNotFound();

    $disabledToken = Str::random(40);
    $player->forceFill(['public_token' => $disabledToken, 'public_enabled_at' => null])->save();
    $this->get('/p/jogadores/'.$disabledToken)->assertNotFound();

    $this->post(route('players.public-link.store', $player))->assertRedirect(route('login'));
    $this->post(route('players.public-link.regenerate', $player))->assertRedirect(route('login'));
    $this->delete(route('players.public-link.destroy', $player))->assertRedirect(route('login'));

    $this->actingAs($foreignTeam);
    $this->post(route('players.public-link.store', $player))->assertNotFound();
    $this->post(route('players.public-link.regenerate', $player))->assertNotFound();
    $this->delete(route('players.public-link.destroy', $player))->assertNotFound();
});

test('página pública do cartão do jogador renderiza componente certo, números corretos e payload sem dados privados', function () {
    [$owner, $scorer] = $this->teamWithPlayer([
        'primary_color' => '#0f766e',
        'secondary_color' => '#eab308',
    ]);
    $scorer->update(['name' => 'Craque da Quadra', 'jersey_number' => 10, 'level' => 4.5]);
    $assist = Player::factory()->for($owner)->create(['name' => 'Garçom', 'jersey_number' => 8, 'level' => 4.0]);

    $payload = matchPayload($owner, $scorer, $assist);
    $payload['started_at'] = '2026-11-19T00:05:00Z';
    $payload['finished_at'] = '2026-11-19T00:30:00Z';
    $payload['home_score'] = 2;
    $payload['goals'][] = [
        'id' => 'goal-2',
        'team' => 'home',
        'scorer_id' => $assist->id,
        'scorer_name' => $assist->name,
        'assist_id' => $scorer->id,
        'assist_name' => $scorer->name,
        'period' => 2,
        'elapsed_seconds' => 120,
        'remaining_seconds' => 480,
        'recorded_at' => '2026-11-19T00:20:00Z',
    ];

    $this->actingAs($owner)->post('/partidas', $payload)->assertRedirect();
    $this->actingAs($owner)->post(route('players.public-link.store', $scorer))->assertRedirect();
    $token = (string) $scorer->fresh()->public_token;

    $this->actingAsGuest();
    $response = $this->get(route('public.players.show', $token));
    $response->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertInertia(fn (Assert $page) => $page
            ->component('public/players/Show')
            ->where('player.name', 'Craque da Quadra')
            ->where('player.jersey_number', 10)
            ->where('player.level', 4.5)
            ->where('player.archived', false)
            ->where('player.games', 1)
            ->where('player.goals', 1)
            ->where('player.assists', 1)
            ->where('player.points', 2)
            ->where('player.points_per_game', 2)
            ->where('player.frequency', 100)
            ->where('player.last_match_at', '18/11/2026 21:30')
            ->where('period_label', 'Tudo')
            ->where('team_colors.secondary_color', '#eab308'));

    $props = $response->viewData('page')['props'];
    assertPlayerPublicPropsHaveNoPrivateData([
        'player' => $props['player'],
        'team_colors' => $props['team_colors'],
        'period_label' => $props['period_label'],
    ]);
    expect($props)->not->toHaveKey('public_link')
        ->and($props['team'])->toBeNull()
        ->and($props['auth']['user'])->toBeNull();
});

test('página pública do jogador inclui Open Graph escapado, imagem PNG 200 para ativo, 404 para desativado e funciona para arquivado com selo', function () {
    [$owner, $player] = $this->teamWithPlayer();
    $player->update([
        'name' => 'Goleador <script>alert(1)</script>',
        'jersey_number' => 10,
        'level' => 5.0,
        'archived_at' => now(),
        'present' => false,
    ]);

    $this->actingAs($owner)->post(route('players.public-link.store', $player))->assertRedirect();
    $token = (string) $player->fresh()->public_token;

    $this->actingAsGuest();
    $this->get(route('public.players.show', $token))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('public/players/Show')
            ->where('player.archived', true))
        ->assertSee('property="og:title"', false)
        ->assertSee('property="og:description"', false)
        ->assertSee('name="twitter:card" content="summary_large_image"', false)
        ->assertSee('Goleador &lt;script&gt;alert(1)&lt;/script&gt; #10 — Hockey Game', false)
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee($owner->email);

    $this->get(route('public.players.image', $token))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'max-age=300, public, s-maxage=300');

    $player->fresh()->forceFill(['public_enabled_at' => null])->save();
    $this->get(route('public.players.image', $token))->assertNotFound();
    $this->get(route('public.players.show', $token))->assertNotFound();
});

test('migration de link público de jogadores é reversível e não destrutiva', function () {
    [$owner, $player] = $this->teamWithPlayer();
    $player->update(['name' => 'Intacto', 'jersey_number' => 77]);

    $migration = require database_path('migrations/2026_11_28_000005_add_public_link_to_players_table.php');
    $migration->down();
    $migration->up();

    $reloaded = Player::withoutGlobalScopes()->findOrFail($player->id);
    expect($reloaded->name)->toBe('Intacto')
        ->and($reloaded->jersey_number)->toBe(77)
        ->and($reloaded->public_token)->toBeNull()
        ->and($reloaded->public_enabled_at)->toBeNull();
});

test('relinker religa gols, assistências e participações órfãs de jogador excluído fisicamente e recriado com variação de acento e caixa, sincronizando cartão, histórico, evolução, ranking e presença', function () {
    [$team, $oldAndre] = $this->teamWithPlayer();
    $oldAndre->update(['name' => 'André', 'jersey_number' => 10, 'level' => 4.5]);
    $bia = Player::factory()->for($team)->create(['name' => 'Bia', 'jersey_number' => 11, 'level' => 4.0]);
    $caio = Player::factory()->for($team)->create(['name' => 'Caio', 'jersey_number' => 12, 'level' => 3.5]);

    $snake = fn (Player $p, ?string $customName = null): array => [
        'id' => $p->id,
        'name' => $customName ?? $p->name,
        'jersey_number' => $p->jersey_number,
        'level' => (float) $p->level,
        'photo_url' => null,
    ];

    // 5 partidas antigas em que André jogou (4 gols e 3 assistências no total)
    $oldDates = [
        ['2026-10-10T23:00:00Z', '2026-10-10T23:30:00Z'],
        ['2026-10-17T23:00:00Z', '2026-10-17T23:30:00Z'],
        ['2026-11-05T23:00:00Z', '2026-11-05T23:30:00Z'],
        ['2026-11-12T23:00:00Z', '2026-11-12T23:30:00Z'],
        ['2026-11-19T23:00:00Z', '2026-11-19T23:30:00Z'],
    ];

    foreach ($oldDates as $index => [$startedAt, $finishedAt])
    {
        $andreScored = $index < 4; // 4 gols nas partidas 0..3
        $andreAssisted = $index < 3; // 3 assistências nas partidas 0..2
        $goals = [];

        if ($andreScored)
        {
            $goals[] = [
                'id' => "old-g1-{$index}",
                'team' => 'home',
                'scorer_id' => $oldAndre->id,
                'scorer_name' => $index % 2 === 0 ? 'André' : '  ANDRE  ',
                'assist_id' => $bia->id,
                'assist_name' => $bia->name,
                'period' => 1,
                'elapsed_seconds' => 45,
                'remaining_seconds' => 555,
                'recorded_at' => $startedAt,
            ];
        }

        if ($andreAssisted)
        {
            $goals[] = [
                'id' => "old-g2-{$index}",
                'team' => 'home',
                'scorer_id' => $bia->id,
                'scorer_name' => $bia->name,
                'assist_id' => $oldAndre->id,
                'assist_name' => $index === 1 ? 'andré' : 'André',
                'period' => 2,
                'elapsed_seconds' => 120,
                'remaining_seconds' => 480,
                'recorded_at' => $startedAt,
            ];
        }

        if ($goals === [])
        {
            $goals[] = [
                'id' => "old-g3-{$index}",
                'team' => 'away',
                'scorer_id' => $caio->id,
                'scorer_name' => $caio->name,
                'assist_id' => null,
                'assist_name' => null,
                'period' => 1,
                'elapsed_seconds' => 60,
                'remaining_seconds' => 540,
                'recorded_at' => $startedAt,
            ];
        }

        $homeGoals = count(array_filter($goals, fn (array $g): bool => $g['team'] === 'home'));
        $awayGoals = count(array_filter($goals, fn (array $g): bool => $g['team'] === 'away'));

        $this->actingAs($team)->post('/partidas', [
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'home_score' => $homeGoals,
            'away_score' => $awayGoals,
            'settings' => ['minutes' => 10, 'periods' => 2, 'rest_seconds' => 120, 'countdown_seconds' => 5],
            'roster' => [
                'home' => ['name' => 'Verdes', 'color' => '#166534', 'players' => [$snake($oldAndre, $index === 2 ? 'Andre' : 'André'), $snake($bia)]],
                'away' => ['name' => 'Azuis', 'color' => '#2563eb', 'players' => [$snake($caio)]],
            ],
            'timeline' => [
                ['at' => $startedAt, 'type' => 'start', 'period' => 1, 'elapsed_seconds' => 0],
                ['at' => $finishedAt, 'type' => 'finish', 'period' => 2, 'elapsed_seconds' => 600],
            ],
            'goals' => $goals,
        ])->assertRedirect();
    }

    // Simula cenário legado: apaga match_players antes do backfill, exclui o jogador fisicamente (disparando nullOnDelete em goals) e roda o backfill 000004
    DB::table('match_players')->delete();
    DB::table('players')->where('id', $oldAndre->id)->delete();

    expect(DB::table('goals')->where('user_id', $team->id)->whereNull('scorer_id')->count())->toBe(4)
        ->and(DB::table('goals')->where('user_id', $team->id)->whereNull('assist_id')->whereNotNull('assist_name')->count())->toBe(3);

    MatchPlayersBackfill::run();

    expect(DB::table('match_players')->where('user_id', $team->id)->whereNull('player_id')->count())->toBe(5);

    // Recria o jogador com mesmo nome normalizado (variação de acento/caixa) e joga a 6ª partida (1 gol e 1 assistência)
    $newAndre = Player::factory()->for($team)->create(['name' => 'André', 'jersey_number' => 10, 'level' => 4.5]);
    expect($newAndre->id)->not->toBe($oldAndre->id);

    $latestStartedAt = '2026-11-26T00:00:00Z';
    $latestFinishedAt = '2026-11-26T00:21:00Z'; // 25/11/2026 21:21 em America/Sao_Paulo

    $this->actingAs($team)->post('/partidas', [
        'started_at' => $latestStartedAt,
        'finished_at' => $latestFinishedAt,
        'home_score' => 2,
        'away_score' => 0,
        'settings' => ['minutes' => 10, 'periods' => 2, 'rest_seconds' => 120, 'countdown_seconds' => 5],
        'roster' => [
            'home' => ['name' => 'Verdes', 'color' => '#166534', 'players' => [$snake($newAndre), $snake($bia)]],
            'away' => ['name' => 'Azuis', 'color' => '#2563eb', 'players' => [$snake($caio)]],
        ],
        'timeline' => [
            ['at' => $latestStartedAt, 'type' => 'start', 'period' => 1, 'elapsed_seconds' => 0],
            ['at' => $latestFinishedAt, 'type' => 'finish', 'period' => 2, 'elapsed_seconds' => 600],
        ],
        'goals' => [
            [
                'id' => 'new-g1',
                'team' => 'home',
                'scorer_id' => $newAndre->id,
                'scorer_name' => $newAndre->name,
                'assist_id' => $bia->id,
                'assist_name' => $bia->name,
                'period' => 1,
                'elapsed_seconds' => 30,
                'remaining_seconds' => 570,
                'recorded_at' => $latestStartedAt,
            ],
            [
                'id' => 'new-g2',
                'team' => 'home',
                'scorer_id' => $bia->id,
                'scorer_name' => $bia->name,
                'assist_id' => $newAndre->id,
                'assist_name' => $newAndre->name,
                'period' => 2,
                'elapsed_seconds' => 90,
                'remaining_seconds' => 510,
                'recorded_at' => $latestStartedAt,
            ],
        ],
    ])->assertRedirect();

    $migration = require database_path('migrations/2026_11_28_000006_relink_orphan_player_stats.php');

    // Antes do relinker, apenas a 6ª partida está vinculada ao novo id (reproduzindo o sintoma exato: JOG 1, GOL 1, AST 1, PTS 2, FRQ 16,7%, PTS/J 2,00)
    $beforeStats = app(PlayerStatsCalculator::class)->playerCardStats($team->id, $newAndre->id);
    expect($beforeStats)->toMatchArray([
        'games' => 1,
        'goals' => 1,
        'assists' => 1,
        'points' => 2,
        'points_per_game' => 2.0,
        'frequency' => 16.7,
        'last_match_at' => '25/11/2026 21:21',
    ]);

    $migration->up();

    // Cartão e página do jogador devem contabilizar todas as 6 partidas, 5 gols e 4 assistências (9 pontos)
    $playerPage = $this->actingAs($team)->get("/estatisticas/jogadores/{$newAndre->id}")->assertOk();
    $playerPage->assertInertia(fn (Assert $page) => $page
        ->component('stats/Player')
        ->where('player.id', $newAndre->id)
        ->where('player.games', 6)
        ->where('player.goals', 5)
        ->where('player.assists', 4)
        ->where('player.points', 9)
        ->where('player.points_per_game', 1.5)
        ->where('player.frequency', 100)
        ->where('player.last_match_at', '25/11/2026 21:21')
        ->has('matches.data', 6)
        ->has('trend', 2));

    $playerProps = $playerPage->viewData('page')['props'];
    $historyGoalsSum = collect($playerProps['matches']['data'])->sum('goals');
    $historyAssistsSum = collect($playerProps['matches']['data'])->sum('assists');
    $trendPointsSum = collect($playerProps['trend'])->sum('points');

    expect($historyGoalsSum)->toBe(5)
        ->and($historyAssistsSum)->toBe(4)
        ->and($trendPointsSum)->toBe(9);

    // Ranking deve ter apenas 1 linha para André (sem órfã duplicada com id negativo) e bater com o cartão
    $rankingResponse = $this->actingAs($team)->get('/estatisticas')->assertOk();
    $rankingPlayers = collect($rankingResponse->viewData('page')['props']['players']);
    $andreRankingRows = $rankingPlayers->filter(
        fn (array $row): bool => OrphanStatsRelinker::normalizeName((string) $row['name']) === 'andre'
    );

    expect($andreRankingRows)->toHaveCount(1)
        ->and($rankingPlayers->where('id', '<', 0)->count())->toBe(0);

    $andreRanking = $andreRankingRows->first();
    expect($andreRanking)->not->toBeNull()
        ->and($andreRanking['id'])->toBe($newAndre->id)
        ->and($andreRanking['games'])->toBe(6)
        ->and($andreRanking['goals'])->toBe(5)
        ->and($andreRanking['assists'])->toBe(4)
        ->and($andreRanking['points'])->toBe(9);

    // Presença deve mostrar 6 de 6 jogos (100%) e última partida igual ao cartão
    $attendanceResponse = $this->actingAs($team)->get('/estatisticas?aba=presenca')->assertOk();
    $attendanceProps = $attendanceResponse->viewData('page')['props']['attendance'];
    $andreAttendance = collect($attendanceProps['players'])->firstWhere('id', $newAndre->id);

    expect($attendanceProps['total_games'])->toBe(6)
        ->and($andreAttendance)->not->toBeNull()
        ->and($andreAttendance['games'])->toBe(6)
        ->and($andreAttendance['total_games'])->toBe(6)
        ->and($andreAttendance['percentage'])->toBe(100.0)
        ->and($andreAttendance['last_match_at'])->toBe('25/11/2026 21:21')
        ->and($andreAttendance['games_since'])->toBe(0);
});

test('relinker não religa nomes ambíguos, respeita índice único em match_players, isola usuários diferentes, é idempotente e reverte no down apenas o que religou', function () {
    [$team, $andre] = $this->teamWithPlayer();
    $andre->update(['name' => '  André  ', 'jersey_number' => 10]);

    // Dois jogadores com o mesmo nome normalizado (um ativo e um arquivado) -> ambíguo, NÃO deve religar
    $joao1 = Player::factory()->for($team)->create(['name' => 'João Pedro', 'jersey_number' => 21]);
    $joao2 = Player::factory()->for($team)->create([
        'name' => 'JOAO   PEDRO',
        'jersey_number' => 22,
        'archived_at' => now(),
        'present' => false,
    ]);

    // Jogador único arquivado -> DEVE religar normalmente
    $archivedUnique = Player::factory()->for($team)->create([
        'name' => 'Léo Arquivado',
        'jersey_number' => 33,
        'archived_at' => now(),
        'present' => false,
    ]);

    // Outro usuário com jogador de mesmo nome ("André") e registros órfãos próprios
    [$otherTeam, $otherAndre] = $this->teamWithPlayer();
    $otherAndre->update(['name' => 'André', 'jersey_number' => 99]);

    [$thirdTeam, $thirdOther] = $this->teamWithPlayer();
    $thirdOther->update(['name' => 'Outro Nome', 'jersey_number' => 55]);

    $this->actingAs($team)->post('/partidas', matchPayload($team, $andre, $joao1))->assertRedirect();
    $match1 = HockeyMatch::withoutGlobalScopes()->where('user_id', $team->id)->latest('id')->firstOrFail();

    $this->actingAs($team)->post('/partidas', matchPayload($team, $andre, $joao1))->assertRedirect();
    $match2 = HockeyMatch::withoutGlobalScopes()->where('user_id', $team->id)->latest('id')->firstOrFail();

    // Na partida 1, criamos órfãos para André (único), Léo Arquivado (único arquivado) e João Pedro (ambíguo)
    DB::table('match_players')->where('match_id', $match1->id)->where('player_id', $andre->id)->update([
        'player_id' => null,
        'player_name' => 'ANDRE',
    ]);
    $orphanLeoMpId = DB::table('match_players')->insertGetId([
        'match_id' => $match1->id,
        'user_id' => $team->id,
        'player_id' => null,
        'player_name' => 'leo   arquivado',
        'team' => 'away',
        'present' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $orphanJoaoMpId = DB::table('match_players')->insertGetId([
        'match_id' => $match1->id,
        'user_id' => $team->id,
        'player_id' => null,
        'player_name' => 'Joao Pedro',
        'team' => 'away',
        'present' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Na partida 2, André JÁ possui linha vinculada (match2, andre->id); inserimos também uma linha órfã duplicada com nome "André"
    $collisionOrphanMpId = DB::table('match_players')->insertGetId([
        'match_id' => $match2->id,
        'user_id' => $team->id,
        'player_id' => null,
        'player_name' => 'André',
        'team' => 'away',
        'present' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Gol órfão de André com assistência órfã de Léo Arquivado na partida 1
    $orphanAndreGoalId = DB::table('goals')->insertGetId([
        'user_id' => $team->id,
        'match_id' => $match1->id,
        'team' => 'home',
        'scorer_id' => null,
        'assist_id' => null,
        'scorer_name' => '  andré ',
        'assist_name' => 'LÉO ARQUIVADO',
        'period' => 1,
        'elapsed_seconds' => 50,
        'remaining_seconds' => 550,
        'recorded_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Gol órfão do nome ambíguo João Pedro
    $orphanJoaoGoalId = DB::table('goals')->insertGetId([
        'user_id' => $team->id,
        'match_id' => $match1->id,
        'team' => 'home',
        'scorer_id' => null,
        'assist_id' => null,
        'scorer_name' => 'João Pedro',
        'assist_name' => 'Joao Pedro',
        'period' => 2,
        'elapsed_seconds' => 100,
        'remaining_seconds' => 500,
        'recorded_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Gol órfão com nome "André" no thirdTeam (que NÃO tem jogador chamado André) -> não pode ligar ao André do $team nem do $otherTeam
    $this->actingAs($thirdTeam)->post('/partidas', matchPayload($thirdTeam, $thirdOther))->assertRedirect();
    $thirdMatch = HockeyMatch::withoutGlobalScopes()->where('user_id', $thirdTeam->id)->firstOrFail();
    $thirdTeamOrphanGoalId = DB::table('goals')->insertGetId([
        'user_id' => $thirdTeam->id,
        'match_id' => $thirdMatch->id,
        'team' => 'home',
        'scorer_id' => null,
        'assist_id' => null,
        'scorer_name' => 'André',
        'assist_name' => null,
        'period' => 1,
        'elapsed_seconds' => 15,
        'remaining_seconds' => 585,
        'recorded_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Gol que JÁ estava vinculado antes do relinker (na partida 2) — não pode ser desfeito pelo down()
    $preLinkedGoalId = Goal::withoutGlobalScopes()
        ->where('match_id', $match2->id)
        ->where('scorer_id', $andre->id)
        ->value('id');
    expect($preLinkedGoalId)->not->toBeNull();

    // 1ª execução do relinker com chunkSize=1
    $relinkedFirstRun = OrphanStatsRelinker::run(chunkSize: 1);

    // Deve ter religado:
    // 1) match_players de André na match1
    // 2) match_players de Léo Arquivado na match1
    // 3) scorer_id de André em $orphanAndreGoalId
    // 4) assist_id de Léo Arquivado em $orphanAndreGoalId
    expect($relinkedFirstRun)->toBe(4);

    expect(DB::table('goals')->where('id', $orphanAndreGoalId)->value('scorer_id'))->toBe($andre->id)
        ->and(DB::table('goals')->where('id', $orphanAndreGoalId)->value('assist_id'))->toBe($archivedUnique->id)
        ->and(DB::table('match_players')->where('id', $orphanLeoMpId)->value('player_id'))->toBe($archivedUnique->id)
        ->and(DB::table('match_players')->where('match_id', $match1->id)->where('player_id', $andre->id)->exists())->toBeTrue();

    // Ambíguo (João Pedro: $joao1 e $joao2) permanece NULL
    expect(DB::table('goals')->where('id', $orphanJoaoGoalId)->value('scorer_id'))->toBeNull()
        ->and(DB::table('goals')->where('id', $orphanJoaoGoalId)->value('assist_id'))->toBeNull()
        ->and(DB::table('match_players')->where('id', $orphanJoaoMpId)->value('player_id'))->toBeNull();

    // Linha órfã que colidiria com (match2, andre->id) permanece NULL
    expect(DB::table('match_players')->where('id', $collisionOrphanMpId)->value('player_id'))->toBeNull();

    // Outro usuário ($thirdTeam) sem jogador "André" permanece NULL (isolamento entre tenants)
    expect(DB::table('goals')->where('id', $thirdTeamOrphanGoalId)->value('scorer_id'))->toBeNull();

    // 2ª execução: totalmente idempotente
    $migration = require database_path('migrations/2026_11_28_000006_relink_orphan_player_stats.php');
    $relinkedSecondRun = OrphanStatsRelinker::run(chunkSize: 1);
    $migration->up();

    expect($relinkedSecondRun)->toBe(0)
        ->and(DB::table('player_relinks')->count())->toBe(4);

    // Reversão (down): desfaz SOMENTE os 4 vínculos registrados em player_relinks e remove a tabela player_relinks
    $migration->down();

    expect(Schema::hasTable('player_relinks'))->toBeFalse()
        ->and(DB::table('goals')->where('id', $orphanAndreGoalId)->value('scorer_id'))->toBeNull()
        ->and(DB::table('goals')->where('id', $orphanAndreGoalId)->value('assist_id'))->toBeNull()
        ->and(DB::table('match_players')->where('id', $orphanLeoMpId)->value('player_id'))->toBeNull()
        ->and(DB::table('match_players')->where('match_id', $match1->id)->where('player_name', 'ANDRE')->value('player_id'))->toBeNull();

    // O gol e o match_player que já pertenciam a André originalmente na partida 2 continuam intactos!
    expect(DB::table('goals')->where('id', $preLinkedGoalId)->value('scorer_id'))->toBe($andre->id)
        ->and(DB::table('match_players')->where('match_id', $match2->id)->where('player_id', $andre->id)->exists())->toBeTrue();

    // Re-executar up() após down() recria a tabela e religa novamente
    $migration->up();
    expect(Schema::hasTable('player_relinks'))->toBeTrue()
        ->and(DB::table('goals')->where('id', $orphanAndreGoalId)->value('scorer_id'))->toBe($andre->id)
        ->and(DB::table('goals')->where('id', $orphanAndreGoalId)->value('assist_id'))->toBe($archivedUnique->id);
});
