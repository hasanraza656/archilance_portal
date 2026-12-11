<?php

namespace App\Http\Controllers\API\Archilens;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Archilens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Machine-to-machine: the AI gateway on the VPS asks "may this person make this call?" before forwarding it to
 * OpenAI / Anthropic, and reports what it used afterwards. Protected by the shared ARCHILENS_GATEWAY_SECRET, never by a
 * user login. The provider keys live only on the gateway.
 */
class GatewayController extends Controller
{
    private function allowed(Request $request): bool
    {
        $secret = (string) config('archilens.gateway_secret');

        return $secret !== '' && hash_equals($secret, (string) $request->bearerToken());
    }

    private function deny(string $code, string $message, int $status, array $extra = [])
    {
        return response()->json(['error' => array_merge(['code' => $code, 'message' => $message], $extra)], $status);
    }

    /** POST /internal/archilens/gateway/authorize {token, run_id, provider, model} */
    public function authorizeCall(Request $request)
    {
        if (!$this->allowed($request)) {
            return response('unauthorized', 401);
        }
        $v = Validator::make($request->all(), [
            'token' => 'required|string|max:200',
            'run_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'provider' => 'required|in:anthropic,openai',
            'model' => 'nullable|string|max:80',
        ]);
        if ($v->fails()) {
            return $this->deny('invalid_request', $v->errors()->first(), 422);
        }

        $token = Archilens::authenticate($request->input('token'));
        if (!$token) {
            return $this->deny('invalid_token', 'Your Archilens sign-in has expired. Please sign in again.', 401);
        }
        $user = User::find($token->user_id);
        if (!Archilens::eligible($user)) {
            return $this->deny('not_allowed', 'Archilens is for Archilance team members.', 403);
        }
        if (!Archilens::enabled()) {
            return $this->deny('not_allowed', 'Archilens is switched off right now.', 403);
        }
        $allowedModels = (array) Archilens::setting('allowed_models');
        $model = (string) $request->input('model', '');
        if ($allowedModels && $model !== '' && !in_array($model, $allowedModels, true)) {
            return $this->deny('model_not_allowed', 'That model is not allowed. Allowed: ' . implode(', ', $allowedModels), 403);
        }
        $runId = (string) $request->input('run_id', '');
        if ($runId === '') {
            return $this->deny('run_required', 'Send the X-Archilens-Run-Id header (one value per family you build).', 400);
        }

        [$ok, $code, $status, $msg] = Archilens::reserveRun((int) $user->id, $runId, (int) $token->id);
        if (!$ok) {
            return $this->deny($code, $msg, $status, ['credits_remaining' => Archilens::quota((int) $user->id)['families_remaining']]);
        }
        $q = Archilens::quota((int) $user->id);

        return response()->json(['ok' => true, 'user_id' => (int) $user->id, 'run_id' => $runId, 'credits_remaining' => $q['families_remaining'], 'quota' => $q]);
    }

    /** POST /internal/archilens/gateway/usage - what a finished call used. Never carries photos or prompts. */
    public function usage(Request $request)
    {
        if (!$this->allowed($request)) {
            return response('unauthorized', 401);
        }
        $v = Validator::make($request->all(), [
            'user_id' => 'required|integer|min:1',
            'run_id' => 'nullable|string|max:64',
            'provider' => 'required|in:anthropic,openai',
            'model' => 'nullable|string|max:80',
            'input_tokens' => 'nullable|integer|min:0',
            'output_tokens' => 'nullable|integer|min:0',
            'cost_usd' => 'nullable|numeric|min:0',
            'latency_ms' => 'nullable|integer|min:0',
            'provider_request_id' => 'nullable|string|max:120',
            'http_status' => 'nullable|integer',
        ]);
        if ($v->fails()) {
            return $this->deny('invalid_request', $v->errors()->first(), 422);
        }
        $in = (int) $request->input('input_tokens', 0);
        $out = (int) $request->input('output_tokens', 0);
        $cost = $request->filled('cost_usd') ? (float) $request->input('cost_usd') : Archilens::cost((string) $request->input('provider'), $request->input('model'), $in, $out);

        DB::table('archilens_usage')->insert([
            'user_id' => (int) $request->input('user_id'),
            'run_id' => $request->input('run_id'),
            'provider' => $request->input('provider'),
            'model' => $request->input('model'),
            'input_tokens' => $in,
            'output_tokens' => $out,
            'cost_usd' => $cost,
            'latency_ms' => $request->input('latency_ms'),
            'provider_request_id' => $request->input('provider_request_id'),
            'http_status' => $request->input('http_status'),
            'created_at' => now(),
        ]);

        return response()->json(['ok' => true, 'cost_usd' => $cost]);
    }
}
