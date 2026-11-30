<?php

declare(strict_types=1);

namespace Owner888\Mysql\Protocol;

use Owner888\Mysql\MysqlError;

/** MySQL authentication token generators (mysql_native_password & caching_sha2_password). */
final class Auth
{
    public const string NATIVE_PASSWORD = 'mysql_native_password';
    public const string CACHING_SHA2 = 'caching_sha2_password';

    public static function scramble(string $plugin, string $password, string $nonce): string
    {
        if ($password === '') {
            return '';
        }

        return match ($plugin) {
            self::NATIVE_PASSWORD => self::nativePassword($password, $nonce),
            self::CACHING_SHA2 => self::cachingSha2($password, $nonce),
            default => throw new MysqlError("Unsupported MySQL authentication plugin: {$plugin}"),
        };
    }

    /** SHA1(password) XOR SHA1(nonce . SHA1(SHA1(password))) */
    public static function nativePassword(string $password, string $nonce): string
    {
        $stage1 = sha1($password, true);
        $stage2 = sha1($stage1, true);
        $token = sha1($nonce . $stage2, true);
        return $stage1 ^ $token;
    }

    /** SHA256(password) XOR SHA256(SHA256(SHA256(password)) . nonce) */
    public static function cachingSha2(string $password, string $nonce): string
    {
        $stage1 = hash('sha256', $password, true);
        $stage2 = hash('sha256', $stage1, true);
        $token = hash('sha256', $stage2 . $nonce, true);
        return $stage1 ^ $token;
    }

    /** Encrypt NUL-terminated password XORed with repeating nonce using the server's RSA public key. */
    public static function encryptPasswordRsa(string $password, string $nonce, string $publicKeyPem): string
    {
        $plain = $password . "\0";
        $nonceLen = strlen($nonce);
        if ($nonceLen === 0) {
            throw new MysqlError('Empty MySQL authentication nonce');
        }

        $xored = '';
        $plainLen = strlen($plain);
        for ($i = 0; $i < $plainLen; $i++) {
            $xored .= $plain[$i] ^ $nonce[$i % $nonceLen];
        }

        $encrypted = '';
        $ok = openssl_public_encrypt($xored, $encrypted, $publicKeyPem, OPENSSL_PKCS1_OAEP_PADDING);
        if (!$ok) {
            throw new MysqlError('Failed to encrypt MySQL password with server RSA key: ' . (openssl_error_string() ?: 'unknown'));
        }
        return $encrypted;
    }
}
