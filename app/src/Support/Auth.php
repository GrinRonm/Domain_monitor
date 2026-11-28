<?php
declare(strict_types=1);

namespace App\Support;

final class Auth
{
    public static function user(): ?string
    {
        $user = Session::get('admin_user');
        if (!is_string($user) || $user === '') {
            return null;
        }
        $lastSeen = (int) Session::get('admin_last_seen', 0);
        $timeout = Env::int('ADMIN_SESSION_LIFETIME', 28800);
        if ($lastSeen > 0 && time() - $lastSeen > $timeout) {
            self::logout();
            return null;
        }
        Session::set('admin_last_seen', time());
        return $user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function attempt(string $user, string $password): bool
    {
        $expectedUser = Env::get('ADMIN_USER', 'admin');
        $hash = Env::get('ADMIN_PASSWORD_HASH');
        $plain = Env::get('ADMIN_PASSWORD');

        $userOk = is_string($expectedUser) && hash_equals($expectedUser, $user);
        $passOk = false;
        if ($hash !== null && $hash !== '') {
            $passOk = password_verify($password, $hash);
        } elseif ($plain !== null && $plain !== '') {
            $passOk = hash_equals($plain, $password);
        }

        if (!$userOk || !$passOk) {
            return false;
        }

        Session::regenerate();
        Session::set('admin_user', $expectedUser);
        Session::set('admin_last_seen', time());
        return true;
    }

    public static function logout(): void
    {
        Session::remove('admin_user');
        Session::remove('admin_last_seen');
        Session::regenerate();
    }

    public static function audit(string $action, ?string $details = null): void
    {
        try {
            DB::execute(
                'INSERT INTO admin_audit (action, details, ip, created_at) VALUES (:action, :details, :ip, :created_at)',
                [
                    'action' => $action,
                    'details' => $details,
                    'ip' => client_ip(),
                    'created_at' => now_iso(),
                ]
            );
        } catch (\Throwable $e) {
            Logger::error('Audit write failed', ['error' => $e->getMessage()]);
        }
    }
}
