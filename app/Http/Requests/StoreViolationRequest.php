<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the Administrator "Record Violation" submission.
 *
 * Replaces the inline $request->validate() block in
 * Admin\ViolationController::store with an identical, reusable rule set.
 * Authorization for recording a violation is handled by the auth:admin route
 * middleware (an authenticated administrator), not here.
 */
class StoreViolationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authentication is enforced by the route middleware (auth:admin /
        // auth:security). The request itself does not re-authorize so it can
        // be shared by both the admin and security record-violation flows.
        return true;
    }

    public function rules(): array
    {
        return [
            'student_number' => [
                'required',
                'exists:users_tbl,student_number',
            ],
            'violation_type_id' => [
                'required',
                'exists:violation_type_tbl,violation_type_id',
            ],
            'violation_date' => [
                'required',
                'date',
            ],
            'description' => [
                'required',
                'string',
                'max:1000',
            ],
            // Optional at the shared request layer because Security and OSS
            // Staff use the same request class. The Admin controller enforces
            // this flag for administrator-recorded violations.
            'identity_confirmed' => [
                'nullable',
                'boolean',
            ],
            // Evidence is optional and reuses the existing evidence subsystem
            // (camera-captured photos + secure PDF uploads), up to 5 files,
            // 5MB each.
            'evidence' => [
                'nullable',
                'array',
                'max:5',
            ],
            'evidence.*' => [
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:5120',
            ],
        ];
    }

    /**
     * ACTIVE-STUDENT RULE (server-side).
     *
     * A violation may only be recorded against an account whose PUPTracker
     * status is Active. IDP authentication and the plain `exists` rule say
     * nothing about whether the student may be acted upon, so the status is
     * re-checked here — on the SERVER, not just in the UI.
     *
     * This closes the bypasses the rule is meant to prevent: a hand-crafted
     * POST, an edited student number, a stale form left open after the account
     * was deactivated, or a disabled button being re-enabled in devtools.
     *
     * Historically recorded violations are untouched; only NEW records are
     * blocked.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Manual evidence uploads are PDF-only. Camera-captured photos
            // remain valid JPG/PNG evidence and are identified by capture_methods.
            foreach ($this->file('evidence', []) as $index => $file) {
                // A failed PHP upload can leave an UploadedFile with an empty
                // or unreadable temporary path. Check validity before inspecting it.
                if (! $file instanceof \Illuminate\Http\UploadedFile || ! $file->isValid()) {
                    $validator->errors()->add(
                        "evidence.$index",
                        'This evidence file could not be uploaded. Please select it again and retry.'
                    );

                    continue;
                }

                // Camera-captured JPG/PNG files remain allowed. Manually selected
                // documents must be PDFs.
                if ($this->input("capture_methods.$index") !== 'camera') {
                    $path = $file->getRealPath();

                    if (! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) {
                        $validator->errors()->add(
                            "evidence.$index",
                            'The uploaded evidence file is unavailable. Please select it again.'
                        );

                        continue;
                    }

                    $extension = strtolower($file->getClientOriginalExtension());
                    $mimeType = $file->getMimeType();

                    if ($extension !== 'pdf' || $mimeType !== 'application/pdf') {
                        $validator->errors()->add(
                            "evidence.$index",
                            'Only PDF documents may be selected in the document upload field.'
                        );
                    }
                }
            }

            $studentNumber = $this->input('student_number');

            if (! is_string($studentNumber) || trim($studentNumber) === '') {
                // The `required` rule already reports this.
                return;
            }

            // Already failed the existence check -> no account to inspect.
            if ($validator->errors()->has('student_number')) {
                return;
            }

            $student = User::query()
                ->where('student_number', $studentNumber)
                ->first();

            // Defensive: the exists rule passed but the row is gone (race).
            if (! $student) {
                $validator->errors()->add('student_number', 'The selected student does not exist.');

                return;
            }

            if (! $student->isActiveAccount()) {
                $validator->errors()->add(
                    'student_number',
                    'Violation cannot be recorded because this student account is inactive.'
                );
            }

        });
    }

    public function messages(): array
    {
        return [
            'student_number.required' => 'A student number is required.',
            'student_number.exists' => 'The selected student does not exist.',
            'violation_type_id.required' => 'A violation type is required.',
            'violation_type_id.exists' => 'The selected violation type is invalid.',
            'violation_date.required' => 'The violation date and time is required.',
            'violation_date.date' => 'Please provide a valid date and time.',
            'description.required' => 'An incident description is required.',
            'description.max' => 'The description may not exceed 1000 characters.',
            'evidence.max' => 'You may attach up to 5 evidence files.',
            'evidence.*.mimes' => 'Evidence must be a JPG, PNG, or PDF file.',
            'evidence.*.max' => 'Each evidence file may not exceed 5MB.',
        ];
    }
}
