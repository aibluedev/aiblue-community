<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\ConversationShares;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ShareController extends Controller
{
    public function preview(string $tenant, string $workspace, string $conversation, ConversationShares $s): JsonResponse
    {
        return response()->json($s->preview($workspace, $conversation))->header('Cache-Control', 'no-store');
    }

    public function create(Request $r, string $tenant, string $workspace, string $conversation, ConversationShares $s): JsonResponse
    {
        $d = $r->validate(['audience' => ['required', 'in:restricted,unlisted'], 'message_ids' => ['required', 'array', 'min:1', 'max:200'], 'message_ids.*' => ['required', 'uuid', 'distinct'], 'recipients' => ['sometimes', 'array', 'max:20'], 'recipients.*' => ['email', 'max:254'], 'expires_at' => ['nullable', 'date', 'after:now', 'before:'.now()->addYear()->toDateString()], 'reviewed' => ['required', 'accepted']]);

        return response()->json($s->create($workspace, $conversation, $d), 201)->header('Cache-Control', 'no-store');
    }

    public function revoke(string $tenant, string $workspace, string $conversation, string $share, ConversationShares $s): JsonResponse
    {
        $s->revoke($workspace, $conversation, $share);

        return response()->json(['revoked' => true]);
    }

    public function policy(Request $r, string $tenant, string $workspace, ConversationShares $s): JsonResponse
    {
        $d = $r->validate(['allow_unlisted' => ['required', 'boolean']]);
        $s->policy($workspace, $d['allow_unlisted']);

        return response()->json(['saved' => true]);
    }

    public function show(Request $r, string $token, ConversationShares $s): Response
    {
        $snapshot = $s->view($token, $r->user()?->id);

        $nonce = base64_encode(random_bytes(24));

        return response()->view('shared-conversation', ['snapshot' => $snapshot, 'nonce' => $nonce])->header('Cache-Control', 'private, no-store, max-age=0')->header('X-Robots-Tag', 'noindex, nofollow, noarchive')->header('Referrer-Policy', 'no-referrer')->header('Content-Security-Policy', "default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; script-src 'nonce-{$nonce}'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    }
}
