<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Brand\Models\Brand;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBrandRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'category_id' => 'required|integer|exists:categories,id',
            // Matches Brand::MAX_ALIASES/MAX_ALIAS_LENGTH, what merge() is held to as well
            'aliases' => 'sometimes|nullable|array|max:' . Brand::MAX_ALIASES,
            'aliases.*' => 'nullable|string|max:' . Brand::MAX_ALIAS_LENGTH,
        ];
    }

    /**
     * Aliases come back trimmed, without blanks or repeats, and as null when there are none.
     */
    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);

        if ($key === null && array_key_exists('aliases', $data)) {
            $aliases = collect($data['aliases'] ?? [])
                ->map(fn ($alias) => trim((string) $alias))
                ->filter(fn ($alias) => trim($alias, " *") !== '')
                ->unique(fn ($alias) => mb_strtolower($alias))
                ->values()
                ->all();

            $data['aliases'] = $aliases === [] ? null : $aliases;
        }

        return $data;
    }
}
