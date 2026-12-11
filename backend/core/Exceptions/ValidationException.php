<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Input failed validation. Details hold field => list of messages.
 */
final class ValidationException extends HttpException
{
    /** @var array<string, array<int, string>> */
    private array $errors;

    /**
     * @param array<string, array<int, string>> $errors
     */
    public function __construct(array $errors, string $message = 'The submitted data is invalid.')
    {
        parent::__construct(422, 'validation_failed', $message, ['fields' => $errors]);
        $this->errors = $errors;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Flatten to "field: message" strings (used for import row reports).
     *
     * @return array<int, string>
     */
    public function flatten(): array
    {
        $flat = [];
        foreach ($this->errors as $field => $messages) {
            foreach ($messages as $message) {
                $flat[] = $field . ': ' . $message;
            }
        }
        return $flat;
    }
}
