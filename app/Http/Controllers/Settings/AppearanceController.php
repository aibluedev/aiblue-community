<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Identity\ChatTypography;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AppearanceController extends Controller
{
    public function update(Request $request, ChatTypography $typography): JsonResponse|RedirectResponse
    {
        $json = $request->expectsJson();
        $data = $request->validate([
            'chat_text_size' => ['required', 'string'],
            'expected_account_id' => [$json ? 'required' : 'sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        if (isset($data['expected_account_id'])) {
            abort_unless((int) $data['expected_account_id'] === $user->id, 409);
        }
        $typography->update($user, $data['chat_text_size']);

        return $json ? response()->json(['chat_text_size' => $data['chat_text_size']]) : back();
    }
}
