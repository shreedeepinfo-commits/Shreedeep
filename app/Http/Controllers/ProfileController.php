<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
        ]);
        // The Super Admin login is fixed to SUPER_ADMIN_EMAIL; changing it here would lock the owner out.
        if ($user->isSuperAdmin() && config('app.super_admin_email') && strtolower($data['email']) !== strtolower($user->email)) {
            return back()->withErrors(['email' => 'The Super Admin email cannot be changed here. Create a separate user for your own WhatsApp panel.'])->withInput();
        }
        $user->update($data);

        return back()->with('status', 'Profile updated.');
    }

    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        $request->user()->update(['password' => Hash::make($data['password'])]);

        return back()->with('status', 'Password changed.');
    }
}
