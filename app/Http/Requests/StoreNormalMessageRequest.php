<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreNormalMessageRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:'.config()->integer('messages.max_text_length')],
            'recipients' => ['required', 'array', 'min:1', 'max:'.config()->integer('messages.max_recipients')],
            'recipients.*' => ['required', 'string', 'numeric', 'regex:/^09\d{9}$/'],
            'reference' => ['required', 'string'],
        ];
    }
}
