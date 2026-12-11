<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Rule;
use App\Core\Validator;
use App\Models\ApiToken;
use App\Repositories\ApiTokenRepository;

/**
 * Issues, verifies and revokes API tokens.
 *
 * Tokens look like "alc_" + 48 hex characters (192 bits of randomness).
 * Only their SHA-256 hash is stored; the plain token is shown once on creation.
 */
final class TokenService
{
    public const PREFIX = 'alc_';
    private const PATTERN = '/^alc_[a-f0-9]{48}$/';
    /** Minimum seconds between last_used_at updates (avoids a DB write per request). */
    private const TOUCH_INTERVAL = 60;

    private ApiTokenRepository $tokens;

    public function __construct(ApiTokenRepository $tokens)
    {
        $this->tokens = $tokens;
    }

    /**
     * @param array<string, mixed> $input name, scope, expires_at
     * @return array{token: string, record: ApiToken}
     */
    public function issue(array $input): array
    {
        $data = Validator::validate($input, [
            'name' => Rule::string(1, 80)->required(),
            'scope' => Rule::enum(ApiToken::SCOPES)->default('read')
                ->normalize(static fn ($v) => is_string($v) ? strtolower(trim($v)) : null),
            'expires_at' => Rule::string(0, 40)->nullable()->check(static function (string $value): ?string {
                $time = strtotime($value);
                if ($time === false) {
                    return 'must be an ISO-8601 date/time';
                }
                return $time <= time() ? 'must be in the future' : null;
            }),
        ]);

        $expiresAt = isset($data['expires_at']) ? gmdate('Y-m-d H:i:s', (int) strtotime((string) $data['expires_at'])) : null;
        $plain = self::PREFIX . bin2hex(random_bytes(24));
        $id = $this->tokens->create(
            (string) $data['name'],
            substr($plain, 0, 12),
            hash('sha256', $plain),
            (string) $data['scope'],
            $expiresAt
        );

        return ['token' => $plain, 'record' => ApiToken::fromRow((array) $this->tokens->find($id))];
    }

    public function authenticate(string $plain): ?ApiToken
    {
        if (!preg_match(self::PATTERN, $plain)) {
            return null;
        }
        $row = $this->tokens->findByHash(hash('sha256', $plain));
        if ($row === null) {
            return null;
        }
        $token = ApiToken::fromRow($row);
        return $token->isActive() ? $token : null;
    }

    public function recordUse(ApiToken $token, string $ip): void
    {
        $last = $token->lastUsedRaw === null ? 0 : (int) strtotime($token->lastUsedRaw . ' UTC');
        if (time() - $last >= self::TOUCH_INTERVAL) {
            $this->tokens->touch($token->id, $ip);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        return array_map(static fn (array $row): array => ApiToken::fromRow($row)->toArray(), $this->tokens->all());
    }

    public function revoke(int $id): ApiToken
    {
        $row = $this->tokens->find($id);
        if ($row === null) {
            throw new NotFoundException('Token not found.');
        }
        $token = ApiToken::fromRow($row);
        if ($token->scope === 'admin' && $token->isActive() && $this->tokens->countActiveAdmins() <= 1) {
            throw new ConflictException('Cannot revoke the last active admin token. Create another admin token first.');
        }
        $this->tokens->revoke($id);
        return ApiToken::fromRow((array) $this->tokens->find($id));
    }
}
