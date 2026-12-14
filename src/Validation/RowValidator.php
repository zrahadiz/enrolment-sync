<?php

declare(strict_types=1);

namespace App\Validation;

use App\Csv\CsvRow;
use App\Domain\NormalisedEnrolment;
use App\Domain\ReasonCode;
use App\Normalisation\CourseCodeNormaliser;
use App\Normalisation\DateTimeNormaliser;
use App\Normalisation\EmailNormaliser;
use App\Normalisation\NameNormaliser;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class RowValidator
{
    private const FIELDS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    public function __construct(
        private EmailNormaliser $emailNormaliser = new EmailNormaliser(),
        private NameNormaliser $nameNormaliser = new NameNormaliser(),
        private CourseCodeNormaliser $courseNormaliser = new CourseCodeNormaliser(),
        private DateTimeNormaliser $dateNormaliser = new DateTimeNormaliser(),
    ) {
    }

    public function validate(CsvRow $row): ValidationResult
    {
        /** @var array<string, string> $values */
        $values = [];
        /** @var array<string, DateTimeImmutable> $dates */
        $dates = [];
        /** @var array<string, list<ValidationError>> $errors */
        $errors = [
            ReasonCode::MissingField->value => [],
            ReasonCode::InvalidEmail->value => [],
            ReasonCode::BadDate->value => [],
            ReasonCode::EndsBeforeStart->value => [],
        ];

        foreach (self::FIELDS as $field) {
            $raw = $row->value($field);
            if ($raw === null || trim($raw) === '') {
                $this->addError($errors, $field, ReasonCode::MissingField, 'Field is required.');
                continue;
            }
            if (!mb_check_encoding($raw, 'UTF-8') || str_contains($raw, "\0")) {
                $this->addError($errors, $field, ReasonCode::MissingField, 'Field contains invalid text.');
                continue;
            }

            if (in_array($field, ['starts_at', 'ends_at', 'source_updated_at'], true)) {
                try {
                    $dates[$field] = $this->dateNormaliser->normalise($raw);
                } catch (InvalidArgumentException) {
                    $this->addError($errors, $field, ReasonCode::BadDate, 'Timestamp is invalid or ambiguous.');
                }
                continue;
            }

            try {
                $value = match ($field) {
                    'email' => $this->emailNormaliser->normalise($raw),
                    'first_name', 'last_name' => $this->nameNormaliser->normalise($raw),
                    'course_code' => $this->courseNormaliser->normalise($raw),
                    default => strtolower(trim($raw)),
                };
            } catch (InvalidArgumentException) {
                $this->addError($errors, $field, ReasonCode::MissingField, 'Field contains invalid text.');
                continue;
            }

            if ($value === '') {
                $this->addError($errors, $field, ReasonCode::MissingField, 'Field is required.');
                continue;
            }
            if ($field === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $this->addError($errors, $field, ReasonCode::InvalidEmail, 'Email address is invalid.');
            } elseif ($field === 'role' && !in_array($value, ['student', 'teacher', 'assistant'], true)) {
                $this->addError(
                    $errors,
                    $field,
                    ReasonCode::MissingField,
                    'Role must be student, teacher or assistant.',
                );
            } elseif ($field === 'status' && !in_array($value, ['active', 'suspended'], true)) {
                $this->addError($errors, $field, ReasonCode::MissingField, 'Status must be active or suspended.');
            } else {
                $values[$field] = $value;
            }
        }

        if (isset($dates['starts_at'], $dates['ends_at']) && $dates['ends_at'] < $dates['starts_at']) {
            $this->addError($errors, 'ends_at', ReasonCode::EndsBeforeStart, 'End time is before start time.');
        }

        $allErrors = array_merge(...array_values($errors));
        if ($allErrors !== []) {
            return ValidationResult::invalid($row->line, $allErrors);
        }

        return ValidationResult::valid($row->line, new NormalisedEnrolment(
            $values['email'],
            $values['first_name'],
            $values['last_name'],
            $values['course_code'],
            $values['role'],
            $dates['starts_at'],
            $dates['ends_at'],
            $values['status'],
            $dates['source_updated_at'],
        ));
    }

    /**
     * @param array<string, list<ValidationError>> $errors
     */
    private function addError(array &$errors, string $field, ReasonCode $reason, string $message): void
    {
        $errors[$reason->value][] = new ValidationError($field, $reason, $message);
    }
}
