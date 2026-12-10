<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Contracts\Dtoable;
use App\Dtos\StoreExpressMessageDto;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreExpressMessageRequest extends FormRequest implements Dtoable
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
            'recipient' => ['required', 'string', 'numeric', 'regex:/^09\d{9}$/'],
            'reference' => ['required', 'string'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    public function toDto(): StoreExpressMessageDto
    {
        $data = $this->safe();

        return new StoreExpressMessageDto(
            message: (string) $data->string('message'),
            recipient: (string) $data->string('recipient'),
            reference: (string) $data->string('reference'),
            expiresAt: $data->date('expires_at'),
        );
    }
}
