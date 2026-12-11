<?php

declare(strict_types=1);

namespace App\Models;

/**
 * API token metadata. The secret itself is never stored, only its SHA-256 hash.
 *
 * Scopes are hierarchical: admin ⊃ write ⊃ read. A Claude/MCP token should
 * always be "read".
 */
final class ApiToken extends Model
{
    public const SCOPES = ['read', 'write', 'admin'];
    private const SCOPE_LEVEL = ['read' => 1, 'write' => 2, 'admin' => 3];

    public int $id;
    public string $name;
    public string $prefix;
    public string $scope;
    public ?string $lastUsedAt;
    public ?string $lastUsedIp;
    public ?string $expiresAt;
    public ?string $revokedAt;
    public ?string $createdAt;
    /** Raw DB value, used to throttle last_used_at updates. */
    public ?string $lastUsedRaw;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $token = new self();
        $token->id = (int) $row['id'];
        $token->name = (string) $row['name'];
        $token->prefix = (string) $row['token_prefix'];
        $token->scope = (string) $row['scope'];
        $token->lastUsedRaw = $row['last_used_at'] ?? null;
        $token->lastUsedAt = self::iso($row['last_used_at'] ?? null);
        $token->lastUsedIp = $row['last_used_ip'] ?? null;
        $token->expiresAt = self::iso($row['expires_at'] ?? null);
        $token->revokedAt = self::iso($row['revoked_at'] ?? null);
        $token->createdAt = self::iso($row['created_at'] ?? null);
        return $token;
    }

    public function allows(string $requiredScope): bool
    {
        return (self::SCOPE_LEVEL[$this->scope] ?? 0) >= (self::SCOPE_LEVEL[$requiredScope] ?? PHP_INT_MAX);
    }

    public function isActive(): bool
    {
        if ($this->revokedAt !== null) {
            return false;
        }
        return $this->expiresAt === null || strtotime($this->expiresAt) > time();
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'scope' => $this->scope,
            'active' => $this->isActive(),
            'last_used_at' => $this->lastUsedAt,
            'last_used_ip' => $this->lastUsedIp,
            'expires_at' => $this->expiresAt,
            'revoked_at' => $this->revokedAt,
            'created_at' => $this->createdAt,
        ];
    }
}
