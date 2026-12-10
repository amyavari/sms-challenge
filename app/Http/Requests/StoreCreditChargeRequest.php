<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Contracts\Dtoable;
use App\Dtos\StoreCreditChargeDto;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreCreditChargeRequest extends FormRequest implements Dtoable
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'integer', 'gt:0'],
        ];
    }

    public function toDto(): StoreCreditChargeDto
    {
        $data = $this->safe();

        return new StoreCreditChargeDto(
            amount: $data->integer('amount'),
        );
    }
}
