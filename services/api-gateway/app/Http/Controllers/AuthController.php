<?php
namespace App\Http\Controllers;
use App\Services\AuthService;
use Illuminate\Http\Request;
class AuthController extends Controller {
    public function login(Request $request, AuthService $auth) {
        $input = $request->validate(['email' => ['required','email'], 'password' => ['required','string']]);
        return response()->json($auth->login($input['email'], $input['password']));
    }
    public function me(Request $request) { return response()->json($request->attributes->get('auth_user')); }
}
