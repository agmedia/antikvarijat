<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;

final class MobileException extends RuntimeException
{
    private string $identifier;

    public function __construct(string $identifier, string $hr, int $status, string $en)
    {
        parent::__construct(app()->isLocale('en') ? $en : $hr, $status);
        $this->identifier = $identifier;
    }

    public function report(): void
    {
        // Only expected, public errors. Do not log request data.
    }

    public function render(Request $request)
    {
        $request->attributes->set('mobile.publicError', true);

        return response()->json(['code' => $this->identifier, 'message' => $this->getMessage()], $this->getCode());
    }
}
