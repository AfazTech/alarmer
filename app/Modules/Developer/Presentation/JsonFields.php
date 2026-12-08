<?php

namespace App\Modules\Developer\Presentation;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class JsonFields
{
    /** Preserve empty strings, objects, number types and whitespace in embedded definitions. */
    public static function object(Request $request, string $field): string
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1048576, 413);
        try {
            $body = json_decode($request->getContent(), false, 32, JSON_THROW_ON_ERROR);
            $value = $body instanceof \stdClass ? ($body->{$field} ?? null) : null;
            if (! $value instanceof \stdClass) {
                throw ValidationException::withMessages([$field => 'JSON object required.']);
            }
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            throw ValidationException::withMessages([$field => 'Invalid JSON.']);
        }
        abort_if(strlen($json) > 65536, 413);

        return $json;
    }
}
