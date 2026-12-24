<?php

namespace App\Http\Requests;

use App\Models\CvDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Accepts the complete new order (not a swap): either section_order[] for the document,
 * or block_order[] together with section_id for one of its sections.
 * The ids must be exactly the ids that belong there, so ids from another document are refused.
 */
class ReorderCvDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'section_order' => ['required_without:block_order', 'array'],
            'section_order.*' => ['integer'],
            'block_order' => ['required_without:section_order', 'array'],
            'block_order.*' => ['integer'],
            'section_id' => ['required_with:block_order', 'integer'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var CvDocument $document */
            $document = $this->route('document');

            if ($this->has('section_order')) {
                $expected = $document->sections()->pluck('id')->all();
                if (! self::sameIds($expected, $this->input('section_order'))) {
                    $validator->errors()->add('section_order', 'Urutan section tidak cocok dengan dokumen ini.');
                }

                return;
            }

            $section = $document->sections()->whereKey($this->input('section_id'))->first();
            if (! $section || ! self::sameIds($section->blocks()->pluck('id')->all(), $this->input('block_order'))) {
                $validator->errors()->add('block_order', 'Urutan blok tidak cocok dengan section ini.');
            }
        }];
    }

    private static function sameIds(array $expected, array $given): bool
    {
        $given = array_map('intval', $given);
        sort($expected);
        sort($given);

        return $expected === $given;
    }
}
