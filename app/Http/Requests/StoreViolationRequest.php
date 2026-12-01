<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreViolationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authentication and role authorization are enforced by route middleware.
        return true;
    }

    public function rules(): array
    {
        return [
            // The selected account ID is the required student identifier.
            // Student number and other profile details may be incomplete.
            'user_id' => ['required', 'integer', 'exists:users_tbl,user_id'],
            'student_number' => ['nullable', 'string', 'max:50'],
            'violation_type_id' => ['required', 'exists:violation_type_tbl,violation_type_id'],
            'violation_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:1000'],
            'identity_confirmed' => ['nullable', 'boolean'],

            // Existing evidence policy: up to 5 files, JPG/JPEG/PNG/PDF,
            // maximum 5 MB per file.
            'evidence' => ['nullable', 'array', 'max:5'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->addSpecificUploadErrors($validator);

            $userId = $this->input('user_id');
            if (! is_numeric($userId) || $validator->errors()->has('user_id')) {
                return;
            }

            $student = User::query()->find((int) $userId);
            if (! $student) {
                $validator->errors()->add('user_id', 'The selected student account does not exist.');
                return;
            }

            if (! $student->isActiveAccount()) {
                $validator->errors()->add(
                    'user_id',
                    'Violation cannot be recorded because this student account is inactive.'
                );
            }
        });
    }

    /** Replace Laravel's generic upload error with the underlying PHP reason. */
    private function addSpecificUploadErrors(Validator $validator): void
    {
        $contentLength = (int) $this->server('CONTENT_LENGTH', 0);
        $postMaxBytes = $this->iniSizeToBytes((string) ini_get('post_max_size'));

        // PHP may discard all form fields and files when post_max_size is exceeded.
        if ($contentLength > 0 && $postMaxBytes > 0 && $contentLength > $postMaxBytes) {
            $validator->errors()->add(
                'evidence',
                'The entire form submission exceeds the server post_max_size limit ('
                    . ini_get('post_max_size')
                    . '). Increase the PHP post_max_size setting or submit smaller files.'
            );
            return;
        }

        $files = $this->file('evidence', []);
        if (! is_array($files)) {
            $files = [$files];
        }

        foreach ($files as $index => $file) {
            if (! $file instanceof UploadedFile || $file->isValid()) {
                continue;
            }

            $field = 'evidence.' . $index;
            $validator->errors()->forget($field);
            $validator->errors()->add($field, $this->uploadErrorMessage($file->getError()));
        }
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE => 'The file exceeds the server upload_max_filesize limit (' . ini_get('upload_max_filesize') . ').',
            UPLOAD_ERR_FORM_SIZE => 'The file exceeds the maximum size allowed by the upload form.',
            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded. Check your connection and try again.',
            UPLOAD_ERR_NO_FILE => 'No file was received. Select the file again and retry.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server is missing its temporary upload directory. Please contact the system administrator.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file to temporary storage. Please contact the system administrator.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload. Please contact the system administrator.',
            default => 'The file could not be uploaded (PHP upload error code: ' . $errorCode . '). Please try again or contact the system administrator.',
        };
    }

    /** Convert PHP size notation (such as 8M or 512K) to bytes. */
    private function iniSizeToBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        return (int) match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function messages(): array
    {
        return [
            'user_id.required' => 'Please select a student account.',
            'user_id.integer' => 'The selected student account is invalid.',
            'user_id.exists' => 'The selected student account does not exist.',
            'violation_type_id.required' => 'A violation type is required.',
            'violation_type_id.exists' => 'The selected violation type is invalid.',
            'violation_date.required' => 'The violation date and time is required.',
            'violation_date.date' => 'Please provide a valid date and time.',
            'description.required' => 'An incident description is required.',
            'description.max' => 'The description may not exceed 1000 characters.',
            'evidence.max' => 'You may attach up to 5 evidence files.',
            'evidence.*.uploaded' => 'The file upload failed. Please check the file and try again.',
            'evidence.*.mimes' => 'Evidence must be a JPG, JPEG, PNG, or PDF file.',
            'evidence.*.max' => 'Each evidence file may not exceed 5MB.',
        ];
    }
}
