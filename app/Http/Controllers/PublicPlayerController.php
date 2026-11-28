<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Models\User;
use App\Support\PlayerStatsCalculator;
use App\Support\PublicShareImage;
use App\Support\TeamColors;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class PublicPlayerController extends Controller
{
    public function __construct(
        private readonly PlayerStatsCalculator $calculator,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $player = $this->publicPlayer($token);
        $stats = $this->calculator->playerCardStats((int) $player->user_id, $player->id);
        $colors = $this->teamColors((int) $player->user_id);

        $response = Inertia::render('public/players/Show', [
            'player' => [
                'name' => $player->name,
                'jersey_number' => (int) $player->jersey_number,
                'level' => (float) $player->level,
                'photo_url' => $player->photo_url,
                'archived' => $player->isArchived(),
                'games' => $stats['games'],
                'goals' => $stats['goals'],
                'assists' => $stats['assists'],
                'points' => $stats['points'],
                'points_per_game' => $stats['points_per_game'],
                'frequency' => $stats['frequency'],
                'last_match_at' => $stats['last_match_at'],
            ],
            'team_colors' => $colors,
            'period_label' => 'Tudo',
        ])
            ->withViewData(['openGraph' => $this->openGraph($player, $stats)])
            ->toResponse($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function image(string $token): Response
    {
        $player = $this->publicPlayer($token);

        if (! PublicShareImage::hasGd())
        {
            return PublicShareImage::fallbackResponse();
        }

        $stats = $this->calculator->playerCardStats((int) $player->user_id, $player->id);
        $colors = $this->teamColors((int) $player->user_id);

        $image = PublicShareImage::createCanvas(1200, 630);
        $navy = PublicShareImage::allocateColor($image, 8, 15, 30);
        $cardBg = PublicShareImage::allocateColor($image, 15, 23, 42);
        $primary = PublicShareImage::color($colors['primary_color'], $image, '#166534');
        $secondary = PublicShareImage::color($colors['secondary_color'], $image, '#f59e0b');
        $white = PublicShareImage::allocateColor($image, 248, 250, 252);
        $muted = PublicShareImage::allocateColor($image, 148, 163, 184);

        imagefill($image, 0, 0, $navy);
        imagefilledrectangle($image, 0, 0, 140, 630, $primary);
        imagefilledrectangle($image, 1060, 0, 1200, 630, $secondary);
        imagefilledrectangle($image, 200, 50, 1000, 580, $cardBg);
        imagefilledrectangle($image, 200, 50, 1000, 60, $primary);
        imagefilledrectangle($image, 200, 570, 1000, 580, $secondary);

        imagestring($image, 5, 240, 88, 'HOCKEY GAME', $white);
        $badge = $player->isArchived() ? 'CARTAO DO JOGADOR - ARQUIVADO' : 'CARTAO DO JOGADOR';
        imagestring($image, 3, 240, 114, $badge, $muted);

        $ptsPerGame = $stats['points_per_game'] !== null
            ? number_format($stats['points_per_game'], 2, ',', '.')
            : '--';
        $frequency = number_format($stats['frequency'], 1, ',', '.').'%';

        PublicShareImage::centerText(
            $image,
            PublicShareImage::safeText($player->name.' #'.$player->jersey_number),
            600,
            190,
            5,
            $white,
        );
        PublicShareImage::centerText(
            $image,
            PublicShareImage::safeText('PTS/J '.$ptsPerGame.'  |  NIVEL '.number_format((float) $player->level, 1, ',', '.').' ESTRELAS'),
            600,
            245,
            4,
            $secondary,
        );
        PublicShareImage::centerText(
            $image,
            PublicShareImage::safeText($stats['games'].' JOG   '.$stats['goals'].' GOL   '.$stats['assists'].' AST'),
            600,
            345,
            5,
            $white,
        );
        PublicShareImage::centerText(
            $image,
            PublicShareImage::safeText($stats['points'].' PTS   '.$frequency.' FRQ'),
            600,
            405,
            5,
            $white,
        );

        $lastLabel = $stats['last_match_at'] !== null
            ? 'ULTIMA PARTIDA: '.$stats['last_match_at']
            : 'SEM PARTIDAS NO PERIODO';
        PublicShareImage::centerText($image, PublicShareImage::safeText($lastLabel), 600, 485, 3, $muted);
        imagestring($image, 3, 240, 535, 'Cartao de estatisticas compartilhavel', $muted);

        return PublicShareImage::pngResponse($image);
    }

    private function publicPlayer(string $token): Player
    {
        return Player::withoutGlobalScope('team')
            ->where('public_token', $token)
            ->whereNotNull('public_enabled_at')
            ->firstOrFail();
    }

    /** @return array{primary_color: string, secondary_color: string} */
    private function teamColors(int $userId): array
    {
        $owner = User::find($userId);

        return [
            'primary_color' => TeamColors::adjustForLightText(
                $owner === null ? '#166534' : TeamColors::normalizeHex($owner->primary_color, TeamColors::DEFAULT_PRIMARY),
            ),
            'secondary_color' => $owner === null
                ? '#f59e0b'
                : TeamColors::normalizeHex($owner->secondary_color, TeamColors::DEFAULT_SECONDARY),
        ];
    }

    /**
     * @param  array{goals: int, assists: int, points: int, games: int, points_per_game: float|null, frequency: float, last_match_at: string|null}  $stats
     * @return array{title: string, description: string, url: string, image: string}
     */
    private function openGraph(Player $player, array $stats): array
    {
        $ptsPerGame = $stats['points_per_game'] !== null
            ? number_format($stats['points_per_game'], 2, ',', '.')
            : '—';
        $description = sprintf(
            '%d jogos · %d gols · %d assistências · %d pontos · Pts/J %s.',
            $stats['games'],
            $stats['goals'],
            $stats['assists'],
            $stats['points'],
            $ptsPerGame,
        );

        return [
            'title' => $player->name.' #'.$player->jersey_number.' — Hockey Game',
            'description' => $description,
            'url' => route('public.players.show', ['token' => $player->public_token]),
            'image' => route('public.players.image', ['token' => $player->public_token]),
        ];
    }
}
