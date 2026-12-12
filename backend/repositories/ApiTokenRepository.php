<?php

declare(strict_types=1);

namespace App\Repositories;

final class ApiTokenRepository extends BaseRepository
{
    /**
     * @return array<string, mixed>|null
     */
    public function findByHash(string $hash): ?array
    {
        return $this->db->fetchOne('SELECT * FROM api_tokens WHERE token_hash = ?', [$hash]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM api_tokens WHERE id = ?', [$id]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT * FROM api_tokens ORDER BY revoked_at IS NOT NULL, created_at DESC');
    }

    public function create(string $name, string $prefix, string $hash, string $scope, ?string $expiresAt): int
    {
        return $this->db->insert(
            'INSERT INTO api_tokens (name, token_prefix, token_hash, scope, expires_at) VALUES (?, ?, ?, ?, ?)',
            [$name, $prefix, $hash, $scope, $expiresAt]
        );
    }

    public function revoke(int $id): bool
    {
        return $this->db->execute(
            'UPDATE api_tokens SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND revoked_at IS NULL',
            [$id]
        ) > 0;
    }

    public function touch(int $id, string $ip): void
    {
        $this->db->execute(
            'UPDATE api_tokens SET last_used_at = CURRENT_TIMESTAMP, last_used_ip = ? WHERE id = ?',
            [substr($ip, 0, 45), $id]
        );
    }

    public function countActiveAdmins(): int
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM api_tokens WHERE scope = 'admin' AND revoked_at IS NULL"
            . ' AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)'
        );
    }
}
