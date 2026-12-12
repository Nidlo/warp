<?php

declare(strict_types=1);

namespace App\Http\Requests\Testing;

use Illuminate\Foundation\Http\FormRequest;

class TestingLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required_without:phone', 'email:rfc', 'max:255'],
            'phone' => ['required_without:email', 'string', 'max:20'],
            'role' => ['sometimes', 'in:client,designer'],
            'onboarded' => ['sometimes', 'boolean'],
        ];
    }
}
