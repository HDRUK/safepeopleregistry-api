<?php

namespace App\Http\Requests\Declarations;

use App\Http\Requests\BaseFormRequest;
use App\Models\CustodianDeclaration;
use Illuminate\Validation\Rule;

class UpdateCustodianDeclarationRequest extends BaseFormRequest
{
    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(CustodianDeclaration::TYPES)],
            'body' => ['nullable', 'string', 'max:50000', 'required_if:type,' . CustodianDeclaration::TYPE_EMBEDDED],
            'file_id' => ['nullable', 'integer', 'required_if:type,' . CustodianDeclaration::TYPE_PDF, 'exists:files,id'],
            'validity_months' => ['present', 'nullable', 'integer', Rule::in(CustodianDeclaration::VALIDITY_OPTIONS)],
            'requires_manual_check' => ['required', 'boolean'],
        ];
    }

    /**
     * Whitespace-only text is no declaration at all.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body')) === '' ? null : $this->input('body')]);
        }
    }
}
