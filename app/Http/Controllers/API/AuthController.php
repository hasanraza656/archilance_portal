<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use App\Models\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Auth;


class AuthController extends Controller
{

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|unique:users,email',
            'username' => 'nullable|string|unique:users,username',
            'phone' => 'nullable|string|unique:users,phone',
            'password' => 'required|string|min:6|confirmed', // expects password_confirmation field
            'profile_pic' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'username' => $request->username,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),
            'contract_status' => 1, // self-registered accounts are not contract-gated
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'User registered successfully.',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'required|string'
        ]);

        $user = User::where('email', $request->login)
            ->orWhere('username', $request->login)
            ->orWhere('phone', $request->login)
            ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        // Employment-contract gate: a NEW employee (user_role 3) cannot log in until
        // they have accepted their contract. All existing users were back-filled to 1,
        // and ONLY role-3 accounts are gated here, so admins, customers and customer
        // team members (which may default to 0) are never locked out by this.
        if ((int) ($user->user_role ?? 0) === 3 && (int) ($user->contract_status ?? 0) === 0) {
            return response()->json([
                'message' => 'Your employment contract is pending acceptance. Please review and accept the contract sent to your email to activate your account.',
                'contract_pending' => true,
            ], 403);
        }

        // ✅ Get client IP
        $ip = $request->header('X-Forwarded-For') ?? $request->ip();

        // Update user with IP and FCM token
        $user->ip_address = $ip;
        $user->fcm_token = $request->fcm_token;
        $user->save();

        $token = $user->createToken('auth_token')->plainTextToken;

        // Tells the portal whether to show the Hiring menu (display only; the Hiring API checks again). Added after the
        // save above, so it is never written to the database.
        $user->setAttribute('hiring_access', self::hiringAccess($user));

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user
        ]);
    }

    private static function hiringAccess(User $user): bool
    {
        try {
            return \App\Services\HiringSetup::ready() && \App\Support\HiringAccess::canManage($user);
        } catch (\Throwable $e) {
            return false;
        }
    }


    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            return response()->json([
                'message' => 'No account found with this email address.'
            ], 404);
        }

        // Generate a new temporary password (same convention as team invites)
        $temporaryPassword = Str::random(8);

        // Send the recovery email FIRST — only persist the new password if the mail
        // actually goes out, so a mail failure can never lock the user out.
        try {
            Mail::send('mails.forgot-password', [
                'name' => $user->name,
                'email' => $user->email,
                'password' => $temporaryPassword,
            ], function ($message) use ($user) {
                $message->to($user->email)
                    ->from('info@archilance.net', 'Archilance LLC')
                    ->subject('Your Archilance Password Has Been Reset');
            });
        } catch (\Throwable $e) {
            \Log::error('Forgot password mail failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Unable to send the recovery email right now. Please try again later.'
            ], 500);
        }

        $user->password = Hash::make($temporaryPassword);
        $user->is_default_pass = 1; // flag as temporary — prompts a change after login
        $user->save();

        return response()->json([
            'message' => 'A new temporary password has been sent to your email address.'
        ]);
    }

    public function logout(Request $request)
    {
        // Delete current access token
        $request->user()->currentAccessToken()->delete();

        // Set fcm_token to null
        $request->user()->update([
            'fcm_token' => null
        ]);

        return response()->json(['message' => 'Logged out']);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $user->setAttribute('hiring_access', self::hiringAccess($user));

        return response()->json($user);
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'nullable|email|unique:users,email,' . $user->id,
            'username' => 'nullable|string|unique:users,username,' . $user->id,
            'phone' => 'nullable|string|unique:users,phone,' . $user->id,
            'profile_pic' => 'nullable|string',
            'password' => 'nullable|string|min:6|confirmed', // expects password_confirmation
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Update user fields
        $user->name = $request->name ?? $user->name;
        $user->email = $request->email ?? $user->email;
        $user->username = $request->username ?? $user->username;
        $user->phone = $request->phone ?? $user->phone;
        $user->profile_pic = $request->profile_pic ?? $user->profile_pic;

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => $user,
        ]);
    }

    public function updateFCMToken(Request $request)
    {

        $user = User::findOrFail(Auth::user()->id);
        $user->fcm_token = $request->fcm_token;
        $user->update();

        \Log::info('update fcm worked: ' . $request->fcm_token);

        return response()->json([
            'message' => 'Token updated successfully.',
            'user' => $user,
        ]);
    }


    public function myNotifications(){

        $notifications = Notification::where('user_id',Auth::user()->id)->orderBy('id','desc')->paginate(10);

        $count_unread = Notification::where('user_id',Auth::user()->id)->where('is_read',0)->count('id');

        return response()->json([
            "notifications"=>$notifications,
            "total_unread" => $count_unread
        ]);

    }

    public function updateReadStatusNotifications(){

        Notification::where('user_id',Auth::user()->id)->update(["is_read"=>1]);

        return response()->json([
            'message' => 'Read status updated successfully.',
        ]);

    }
}
