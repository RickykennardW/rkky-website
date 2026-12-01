<?php

namespace App\Services\Supabase;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ServiceException extends HttpException
{
    public function render(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], $this->getStatusCode(), $this->getHeaders());
        }

        return response()->view('errors.supabase', ['message' => $this->getMessage()], $this->getStatusCode(), $this->getHeaders());
    }
}
