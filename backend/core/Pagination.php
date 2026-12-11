<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\ValidationException;

/**
 * page/per_page query parameters and the pagination block of list responses.
 */
final class Pagination
{
    public int $page;
    public int $perPage;

    public function __construct(int $page, int $perPage)
    {
        $this->page = $page;
        $this->perPage = $perPage;
    }

    public static function fromRequest(Request $request, int $default = 50, int $max = 200): self
    {
        $errors = [];
        $page = Validator::toInt($request->query('page', 1) ?? 1);
        if ($page === null || $page < 1 || $page > 100000) {
            $errors['page'][] = 'must be an integer between 1 and 100000';
        }
        $perPage = Validator::toInt($request->query('per_page', $default) ?? $default);
        if ($perPage === null || $perPage < 1 || $perPage > $max) {
            $errors['per_page'][] = sprintf('must be an integer between 1 and %d', $max);
        }
        if ($errors !== []) {
            throw new ValidationException($errors, 'Invalid pagination parameters.');
        }
        return new self((int) $page, (int) $perPage);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * @return array<string, int>
     */
    public function meta(int $total): array
    {
        return [
            'page' => $this->page,
            'per_page' => $this->perPage,
            'total' => $total,
            'total_pages' => $total === 0 ? 0 : (int) ceil($total / $this->perPage),
        ];
    }
}
