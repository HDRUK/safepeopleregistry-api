<?php

namespace App\Http\Requests\Declarations;

use App\Http\Requests\BaseFormRequest;

class SignUserDeclarationRequest extends BaseFormRequest
{
    /**
     * Exactly one of signed_name (embedded) or file_id (pdf). Whether it matches the
     * declaration's type is checked by the service.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'signed_name' => ['nullable', 'string', 'max:255', 'required_without:file_id', 'prohibits:file_id'],
            'file_id' => ['nullable', 'integer', 'required_without:signed_name'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('signed_name')) && trim($this->input('signed_name')) === '') {
            $this->merge(['signed_name' => null]);
        }
    }
}
