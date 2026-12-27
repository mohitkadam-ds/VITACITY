<?php

const VITACITY_USER_QR_PREFIX = 'VTCU-';

function vitacityNormalizeUserQrToken(string $raw): string
{
    $token = trim($raw);
    if ($token === '') {
        return '';
    }

    if (stripos($token, VITACITY_USER_QR_PREFIX) === 0) {
        return $token;
    }

    if (stripos($token, 'USER:') === 0) {
        return substr($token, 5);
    }

    return $token;
}

function vitacityGenerateUserQrToken(): string
{
    return VITACITY_USER_QR_PREFIX . bin2hex(random_bytes(16));
}

function vitacityEnsureUserQr(string $userId): array
{
    global $db;

    $existing = adminFetchOne(
        $db,
        'SELECT id, user_id, qr_token, created_at FROM user_qr WHERE user_id = :user_id LIMIT 1',
        ['user_id' => $userId]
    );
    if ($existing) {
        return $existing;
    }

    $token = vitacityGenerateUserQrToken();
    $attempts = 0;

    while ($attempts < 3) {
        try {
            $qrId = adminGenerateUuid($db);
            adminExec($db, 'INSERT INTO user_qr (id, user_id, qr_token) VALUES (:id, :user_id, :qr_token)', [
                'id' => $qrId,
                'user_id' => $userId,
                'qr_token' => $token,
            ]);

            return [
                'id' => $qrId,
                'user_id' => $userId,
                'qr_token' => $token,
                'created_at' => date('Y-m-d H:i:s'),
            ];
        } catch (Throwable $e) {
            $attempts += 1;
            $token = vitacityGenerateUserQrToken();
        }
    }

    throw new Exception('Unable to generate QR token');
}
