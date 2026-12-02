<?php
declare(strict_types=1);

final class RateLimiter
{
    const PIN_IDENTIFIER_PREFIX = 'shopfloor-pin:';

    public static function isPinLoginBlocked(PDO $pdo, string $identifier, string $ipAddress): bool
    {
        try {
            $stmt = $pdo->prepare(
                "WITH failures AS (
                     SELECT id, attempted_at FROM login_attempts
                     WHERE identifier = :identifier AND ip_address = :ip AND was_success = 0
                       AND id > COALESCE((
                           SELECT MAX(id) FROM login_attempts
                           WHERE identifier = :identifier AND ip_address = :ip AND was_success = 1
                       ), 0)
                 ), streak AS (
                     SELECT COUNT(*) AS total FROM failures
                 )
                 SELECT attempted_at > datetime('now', '-60 seconds')
                 FROM failures
                 WHERE (SELECT total FROM streak) >= 30
                 ORDER BY id DESC
                 LIMIT 1 OFFSET (SELECT total % 30 FROM streak)"
            );
            $stmt->execute(['identifier' => $identifier, 'ip' => $ipAddress]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable $exception) {
            error_log('[GesTisser] RateLimiter read failed: ' . $exception->getMessage());
            return false;
        }
    }

    public static function clearPinLoginFailures(PDO $pdo): int
    {
        $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE identifier GLOB ? AND was_success = 0');
        $stmt->execute([self::PIN_IDENTIFIER_PREFIX . '*']);
        return $stmt->rowCount();
    }

    public static function tooManyLoginAttempts(PDO $pdo, string $identifier, string $ipAddress, int $maxAttempts = 5, int $windowSeconds = 900): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND ip_address = ? AND attempted_at >= datetime(\'now\', ? ) AND was_success = 0');
            $stmt->execute([$identifier, $ipAddress, '-' . $windowSeconds . ' seconds']);

            return (int) $stmt->fetchColumn() >= $maxAttempts;
        } catch (Throwable $exception) {
            error_log('[GesTisser] RateLimiter read failed: ' . $exception->getMessage());
            return false;
        }
    }

    public static function recordLoginAttempt(PDO $pdo, string $identifier, string $ipAddress, bool $success)
    {
        try {
            $stmt = $pdo->prepare('INSERT INTO login_attempts(identifier, ip_address, was_success) VALUES (?, ?, ?)');
            $stmt->execute([$identifier, $ipAddress, $success ? 1 : 0]);
        } catch (Throwable $exception) {
            error_log('[GesTisser] RateLimiter write failed: ' . $exception->getMessage());
        }
    }
}
