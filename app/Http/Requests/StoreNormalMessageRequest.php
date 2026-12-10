<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Contracts\Dtoable;
use App\Dtos\StoreNormalMessageDto;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreNormalMessageRequest extends FormRequest implements Dtoable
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

    public function toDto(): StoreNormalMessageDto
    {
        $data = $this->safe();

        return new StoreNormalMessageDto(
            message: (string) $data->string('message'),
            recipients: $data->array('recipients'),
            reference: (string) $data->string('reference'),
        );
    }
}
