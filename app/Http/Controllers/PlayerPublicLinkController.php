<?php

namespace App\Http\Controllers;

use App\Models\Player;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlayerPublicLinkController extends Controller
{
    public function store(Request $request, Player $player): RedirectResponse|JsonResponse
    {
        DB::transaction(function () use ($player): void {
            if ($player->public_token === null)
            {
                $player->public_token = Str::random(40);
            }

            $player->public_enabled_at ??= Carbon::now();
            $player->save();
        });

        if ($request->wantsJson())
        {
            return response()->json([
                'enabled' => true,
                'url' => route('public.players.show', ['token' => $player->public_token]),
            ]);
        }

        return back()->with('success', 'Link público ativado.');
    }

    public function regenerate(Request $request, Player $player): RedirectResponse|JsonResponse
    {
        DB::transaction(function () use ($player): void {
            $oldToken = $player->public_token;
            do
            {
                $newToken = Str::random(40);
            }
            while ($newToken === $oldToken);

            $player->public_token = $newToken;
            $player->public_enabled_at = Carbon::now();
            $player->save();
        });

        if ($request->wantsJson())
        {
            return response()->json([
                'enabled' => true,
                'url' => route('public.players.show', ['token' => $player->public_token]),
            ]);
        }

        return back()->with('success', 'Link público regenerado.');
    }

    public function destroy(Request $request, Player $player): RedirectResponse|JsonResponse
    {
        DB::transaction(function () use ($player): void {
            $player->public_token = null;
            $player->public_enabled_at = null;
            $player->save();
        });

        if ($request->wantsJson())
        {
            return response()->json([
                'enabled' => false,
                'url' => null,
            ]);
        }

        return back()->with('success', 'Link público desativado.');
    }
}
