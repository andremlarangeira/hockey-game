<?php

namespace App\Http\Controllers;

use App\Models\HockeyMatch;
use App\Support\PublicShareImage;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class PublicMatchController extends Controller
{
    public function __construct(
        private readonly MatchPresenter $presenter,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $match = $this->publicMatch($token);

        $response = Inertia::render('public/matches/Show', $this->presenter->publicProps($match))
            ->withViewData(['openGraph' => $this->openGraph($match)])
            ->toResponse($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function image(string $token): Response
    {
        $match = $this->publicMatch($token);

        if (! PublicShareImage::hasGd())
        {
            return PublicShareImage::fallbackResponse();
        }

        $image = PublicShareImage::createCanvas(1200, 630);
        $navy = PublicShareImage::allocateColor($image, 8, 15, 30);
        $homeColor = PublicShareImage::color($match->roster->home->color, $image);
        $awayColor = PublicShareImage::color($match->roster->away->color, $image);
        $white = PublicShareImage::allocateColor($image, 248, 250, 252);
        $muted = PublicShareImage::allocateColor($image, 148, 163, 184);
        imagefill($image, 0, 0, $navy);
        imagefilledrectangle($image, 0, 0, 180, 630, $homeColor);
        imagefilledrectangle($image, 1020, 0, 1200, 630, $awayColor);

        imagestring($image, 5, 48, 42, 'HOCKEY GAME', $white);
        PublicShareImage::centerText($image, PublicShareImage::safeText($match->roster->home->name), 250, 190, 5, $white);
        PublicShareImage::centerText($image, PublicShareImage::safeText($match->roster->away->name), 950, 190, 5, $white);
        PublicShareImage::centerText($image, $match->home_score.'  x  '.$match->away_score, 600, 280, 5, $white);
        $date = ($match->finished_at ?? $match->started_at)?->timezone(config('app.display_timezone'))->format('d/m/Y H:i') ?? 'Partida salva';
        PublicShareImage::centerText($image, PublicShareImage::safeText($date), 600, 375, 4, $muted);

        $scorers = $this->scorers($match);
        if ($scorers !== [])
        {
            imagestring($image, 3, 48, 465, 'ARTILHEIROS', $muted);
            PublicShareImage::centerText($image, PublicShareImage::safeText(implode(' · ', $scorers)), 600, 510, 4, $white);
        }

        imagestring($image, 3, 48, 565, 'Placar compartilhável', $muted);

        return PublicShareImage::pngResponse($image);
    }

    private function publicMatch(string $token): HockeyMatch
    {
        return HockeyMatch::withoutGlobalScope('team')
            ->where('public_token', $token)
            ->whereNotNull('public_enabled_at')
            ->firstOrFail();
    }

    /** @return array{title: string, description: string, url: string, image: string} */
    private function openGraph(HockeyMatch $match): array
    {
        $date = ($match->finished_at ?? $match->started_at)?->timezone(config('app.display_timezone'))->format('d/m/Y H:i') ?? 'Data não informada';
        $description = 'Partida em '.$date.'.';
        $scorers = $this->scorers($match);
        if ($scorers !== [])
        {
            $description .= ' Gols: '.implode(', ', $scorers).'.';
        }

        return [
            'title' => $match->roster->home->name.' '.$match->home_score.' x '.$match->away_score.' '.$match->roster->away->name,
            'description' => $description,
            'url' => route('public.matches.show', ['token' => $match->public_token]),
            'image' => route('public.matches.image', ['token' => $match->public_token]),
        ];
    }

    /** @return list<string> */
    private function scorers(HockeyMatch $match): array
    {
        $props = $this->presenter->publicProps($match);
        $goals = $props['goals'] ?? [];
        if (! is_array($goals))
        {
            return [];
        }
        $scorers = [];
        foreach ($goals as $goal)
        {
            if (! is_array($goal))
            {
                continue;
            }
            $name = $goal['scorer_name'] ?? null;
            if (is_string($name) && $name !== '' && ! in_array($name, $scorers, true))
            {
                $scorers[] = $name;
            }
            if (count($scorers) === 3)
            {
                break;
            }
        }

        return $scorers;
    }
}
