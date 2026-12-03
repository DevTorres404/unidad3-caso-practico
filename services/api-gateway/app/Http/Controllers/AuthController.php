<?php
namespace App\Http\Controllers;
use App\Services\AuthService;
use Illuminate\Http\Request;
class AuthController extends Controller {
    public function login(Request $request, AuthService $auth) {
        $input = $request->validate(['email' => ['required','email'], 'password' => ['required','string']]);
        return response()->json($auth->login($input['email'], $input['password']));
    }
    public function register(Request $request, AuthService $auth) {
        $input = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);
        return response()->json($auth->register($input['name'], $input['email'], $input['password']), 201);
    }
    public function me(Request $request) { return response()->json($request->attributes->get('auth_user')); }
}
