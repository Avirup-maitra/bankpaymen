<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\LoginCaptcha;
use Illuminate\Http\Response;

class CaptchaController extends Controller
{
    public function show(): Response
    {
        $code = LoginCaptcha::generate();

        return response(LoginCaptcha::svg($code), 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
