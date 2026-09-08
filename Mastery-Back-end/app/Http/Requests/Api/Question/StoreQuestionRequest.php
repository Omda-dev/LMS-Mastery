<?php

namespace App\Http\Requests\Api\Question;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionType;
use App\Http\Requests\Api\Question\Concerns\ValidatesQuestionAnswer;
use App\Models\Topic;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreQuestionRequest extends FormRequest
{
    use ValidatesQuestionAnswer;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:10000'],
            'type' => ['required', Rule::in(QuestionType::values())],
            'topic_id' => [
                'required',
                'uuid',
                Rule::exists('topics', 'id')->where(fn ($query) => $query
                    ->where('kind', Topic::KIND_TOPIC)
                    ->where('status', Topic::STATUS_ACTIVE)),
            ],
            'difficulty' => ['required', Rule::in(QuestionDifficulty::values())],
            'marks' => ['required', 'numeric', 'gt:0', 'max:9999.99'],
            'language' => ['required', Rule::in(['en', 'ar'])],
            'source' => ['required', Rule::in(QuestionSource::values())],
            'generation_brief' => ['nullable', 'string', 'max:10000', 'required_if:source,ai'],
            'explanation' => ['nullable', 'string', 'max:10000'],
            'answer' => ['required', 'array'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateTypeSpecificAnswer($validator)];
    }
}
