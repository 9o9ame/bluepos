<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePlatformAppearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The platform middleware authenticates this personal-account endpoint.
    }

    public function rules(): array
    {
        return [
            'theme' => ['required', 'string', Rule::in(['system', 'light', 'dark'])],
            'skin' => ['required', 'string', Rule::in(['classic', 'hybrid', 'advanced'])],
            'font' => ['required', 'string', Rule::in(['skin-default', 'inter', 'roboto-condensed', 'segoe-ui', 'tahoma', 'arial'])],
            'primaryTheme' => ['required', 'string', Rule::in(['indigo', 'blue', 'emerald', 'teal', 'purple', 'slate'])],
            'density' => ['required', 'string', Rule::in(['compact', 'comfortable'])],
            'radius' => ['required', 'string', Rule::in(['small', 'medium', 'large'])],
            'shadow' => ['required', 'string', Rule::in(['none', 'soft', 'normal', '3d'])],
            'animations' => ['required', 'boolean'],
        ];
    }
}
