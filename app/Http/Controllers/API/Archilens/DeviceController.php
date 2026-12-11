<?php

namespace App\Http\Controllers\API\Archilens;

use App\Http\Controllers\Controller;
use App\Services\Archilens;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The portal side of "Connect Archilens": a signed-in team member checks the code the add-in showed, approves or
 * declines it, and manages the apps already connected to their account. Uses the normal portal login (Bearer token
 * from the React app), so there is no cookie to forge.
 */
class DeviceController extends Controller
{
    private function normalise(?string $code): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));

        return strlen($c) === 8 ? substr($c, 0, 4) . '-' . substr($c, 4) : '';
    }

    private function pending(string $userCode): ?object
    {
        if ($userCode === '') {
            return null;
        }
        $row = DB::table('archilens_device_codes')->where('user_code', $userCode)->first();
        if (!$row || $row->status !== 'pending' || Carbon::parse($row->expires_at)->isPast()) {
            return null;
        }

        return $row;
    }

    /** GET /archilens/device?code=ABCD-EFGH */
    public function lookup(Request $request)
    {
        if (!Archilens::eligible($request->user())) {
            return response()->json(['message' => 'Archilens is for Archilance team members.', 'code' => 'not_allowed'], 403);
        }
        $row = $this->pending($this->normalise($request->query('code')));
        if (!$row) {
            return response()->json(['message' => 'That code is not valid or has expired. Start the sign-in again in Revit.', 'code' => 'unknown_code'], 404);
        }

        return response()->json([
            'user_code' => $row->user_code,
            'device_name' => $row->device_name,
            'revit_version' => $row->revit_version,
            'client_version' => $row->client_version,
            'requested_at' => Carbon::parse($row->created_at)->toIso8601String(),
            'expires_at' => Carbon::parse($row->expires_at)->toIso8601String(),
        ]);
    }

    /** POST /archilens/device/approve {user_code} */
    public function approve(Request $request)
    {
        return $this->decide($request, true);
    }

    /** POST /archilens/device/deny {user_code} */
    public function deny(Request $request)
    {
        return $this->decide($request, false);
    }

    private function decide(Request $request, bool $approve)
    {
        $user = $request->user();
        if (!Archilens::eligible($user)) {
            return response()->json(['message' => 'Archilens is for Archilance team members.', 'code' => 'not_allowed'], 403);
        }
        $row = $this->pending($this->normalise($request->input('user_code')));
        if (!$row) {
            return response()->json(['message' => 'That code is not valid or has expired. Start the sign-in again in Revit.', 'code' => 'unknown_code'], 404);
        }
        $done = DB::table('archilens_device_codes')->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => $approve ? 'approved' : 'denied', 'user_id' => $user->id, 'updated_at' => now()]);
        if (!$done) {
            return response()->json(['message' => 'That code was already answered.', 'code' => 'unknown_code'], 409);
        }
        Archilens::audit($approve ? 'connect_approved' : 'connect_denied', (int) $user->id, (int) $user->id, ['device' => $row->device_name, 'revit' => $row->revit_version], $request->ip());

        return response()->json(['ok' => true, 'status' => $approve ? 'approved' : 'denied']);
    }

    /** GET /archilens/devices - this person's connected apps. */
    public function devices(Request $request)
    {
        $rows = DB::table('archilens_tokens')->where('user_id', $request->user()->id)->whereNull('revoked_at')
            ->where('refresh_expires_at', '>', now())->orderByDesc('last_used_at')
            ->get(['id', 'device_name', 'revit_version', 'client_version', 'last_used_at', 'created_at']);

        return response()->json(['data' => $rows, 'quota' => Archilens::quota((int) $request->user()->id)]);
    }

    /** DELETE /archilens/devices/{id} */
    public function revoke(Request $request, int $id)
    {
        $row = DB::table('archilens_tokens')->where('id', $id)->where('user_id', $request->user()->id)->whereNull('revoked_at')->first();
        if (!$row) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        Archilens::revokeToken($id, 'user');
        Archilens::audit('revoked', (int) $request->user()->id, (int) $request->user()->id, ['token_id' => $id, 'device' => $row->device_name], $request->ip());

        return response()->json(['ok' => true]);
    }
}
