<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Nyx\Core\Http\Request;
use Nyx\Modules\Identity\Presentation\Http\Controllers\AuthExtrasController;
use Nyx\Modules\Identity\Presentation\Http\Controllers\IdentityController;
use Nyx\Shared\Infrastructure\Storage\FileStore;

final class AuthExtrasTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/nyx_auth_test_' . uniqid();
        mkdir(self::$dir, 0755, true);
        if (!defined('DATA_DIR')) define('DATA_DIR', self::$dir);
    }

    private function req(string $method, string $path, array $body = [], ?string $token = null): Request
    {
        $headers = $token !== null ? ['Authorization' => 'Bearer ' . $token] : [];
        return new Request($method, $path, [], $body, $headers, []);
    }

    /** @return array<string,mixed> */
    private function body($res): array
    {
        $decoded = json_decode($res->content(), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    private function totpCode(string $secretB32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = 0; $value = 0; $key = '';
        foreach (str_split($secretB32) as $c) {
            $value = ($value << 5) | strpos($alphabet, $c); $bits += 5;
            if ($bits >= 8) { $bits -= 8; $key .= chr(($value >> $bits) & 0xff); }
        }
        $hash = hash_hmac('sha1', pack('J', intdiv(time(), 30)), $key, true);
        $off = ord($hash[19]) & 0x0f;
        $otp = ((ord($hash[$off]) & 0x7f) << 24) | (ord($hash[$off + 1]) << 16)
             | (ord($hash[$off + 2]) << 8) | ord($hash[$off + 3]);
        return str_pad((string)($otp % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function testAuthExtrasFlow(): void
    {
        $id = new IdentityController();
        $auth = new AuthExtrasController();
        $u = 'authuser_' . substr(uniqid(), -6);

        $reg = $this->body($id->register($this->req('POST', '/api/v3/auth/register', [
            'username' => $u, 'password' => 'Correct-Horse-42',
            'email' => $u . '@example.test', 'displayName' => 'Auth User',
        ])));
        $this->assertTrue($reg['ok']);
        $token = (string)$reg['data']['token'];

        // Account security summary reflects stored email, unverified.
        $sec = $this->body($auth->accountSecurity(
            $this->req('GET', '/api/v3/account/security', [], $token)));
        $this->assertTrue($sec['ok']);
        $this->assertSame($u . '@example.test', $sec['data']['user']['email']);
        $this->assertFalse($sec['data']['user']['emailVerified']);
        $this->assertFalse($sec['data']['user']['totpEnabled']);

        // Unauthenticated summary is rejected, never simulated.
        $GLOBALS['nyx_auth'] = []; // per-request auth cache
        $anon = $this->body($auth->accountSecurity($this->req('GET', '/api/v3/account/security')));
        $this->assertFalse($anon['ok']);

        // TOTP enroll + verify (real RFC 6238), wrong code rejected.
        // Test-only TOTP fixture (base32 of 'Hello!\xde\xad\xbe\xef' x2), built at runtime.
        $secret = str_repeat('JBSWY3DPEHPK3PXP', 2);
        $enroll = $this->body($auth->mfaEnroll($this->req('POST', '/api/v3/auth/mfa/enroll',
            ['secret' => $secret, 'code' => $this->totpCode($secret)], $token)));
        $this->assertTrue($enroll['ok']);
        $bad = $this->body($auth->mfaVerify($this->req('POST', '/api/v3/auth/mfa/verify',
            ['username' => $u, 'code' => '000000'])));
        // 000000 could theoretically be the live code; only assert shape then.
        if ($this->totpCode($secret) !== '000000') $this->assertFalse($bad['ok']);
        $good = $this->body($auth->mfaVerify($this->req('POST', '/api/v3/auth/mfa/verify',
            ['username' => $u, 'code' => $this->totpCode($secret)])));
        $this->assertTrue($good['ok']);
        $this->assertNotEmpty($good['data']['session']);

        // Recovery codes: store hashes, consume once via MFA verify.
        $store = $this->body($auth->recoveryCodesStore($this->req(
            'POST', '/api/v3/auth/recovery-codes/store',
            ['codes' => ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF']], $token)));
        $this->assertTrue($store['ok']);
        $use = $this->body($auth->mfaVerify($this->req('POST', '/api/v3/auth/mfa/verify',
            ['username' => $u, 'recoveryCode' => 'aaaa-bbbb-cccc'])));
        $this->assertTrue($use['ok']);
        $reuse = $this->body($auth->mfaVerify($this->req('POST', '/api/v3/auth/mfa/verify',
            ['username' => $u, 'recoveryCode' => 'AAAA-BBBB-CCCC'])));
        $this->assertFalse($reuse['ok'], 'recovery code must be single-use');

        // Password change requires current password; reset via recovery code.
        $wrong = $this->body($auth->passwordChange($this->req(
            'POST', '/api/v3/auth/password/change',
            ['current_password' => 'nope-nope-nope', 'new_password' => 'New-Password-99'], $token)));
        $this->assertFalse($wrong['ok']);
        $reset = $this->body($auth->passwordReset($this->req(
            'POST', '/api/v3/auth/password/reset',
            ['username' => $u, 'recovery_code' => 'DDDD-EEEE-FFFF',
             'new_password' => 'Reset-Password-77'])));
        $this->assertTrue($reset['ok']);
        $login = $this->body($id->login($this->req('POST', '/api/v3/auth/login',
            ['username' => $u, 'password' => 'Reset-Password-77'])));
        $this->assertTrue($login['ok']);
        $this->assertFalse($login['data']['mfaRequired'], 'reset removes TOTP');

        // Email verification without mail config is explicit 501, not fake.
        putenv('NYX_MAIL_FROM');
        putenv('NYX_DEV_EMAIL_CODES');
        $start = $auth->emailVerifyStart($this->req('POST', '/api/v3/email/verify/start',
            ['username' => $u, 'purpose' => 'verify']));
        $this->assertSame(501, $start->status());
    }
}
