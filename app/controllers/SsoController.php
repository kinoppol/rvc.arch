<?php
declare(strict_types=1);

/**
 * Sign-in through RVC-ONE (SSO gateway at workspace.rvc.ac.th).
 *
 *   GET  /sso/login  → store a random state, redirect to the RVC-ONE authorize page
 *   POST /callback   → token_id + token_key + state from RVC-ONE; verified server-side
 *   GET  /callback   → ?error=access_denied when the user declines consent
 *
 * The callback is a cross-site POST, so a SameSite=Lax session cookie is not sent
 * with it. The state is therefore also kept in a short-lived SameSite=None cookie
 * (HTTPS) so the CSRF check still works.
 */
final class SsoController
{
    private const STATE_COOKIE = 'oa_state';
    private const STATE_TTL    = 600; // seconds

    public function start(): void
    {
        if (Auth::check()) {
            redirect(Auth::homeUrl());
        }
        $state = bin2hex(random_bytes(16));
        $_SESSION['oa_state'] = $state;
        $this->stateCookie($state, time() + self::STATE_TTL);

        header('Location: ' . OaClient::fromConfig()->authorizeUrl($state));
        exit;
    }

    /** GET: the user declined (or the IdP reported another error). */
    public function callbackGet(): void
    {
        $error = (string) ($_GET['error'] ?? '');
        flash($error === 'access_denied'
            ? 'ยกเลิกการเข้าสู่ระบบผ่าน RVC-ONE แล้ว — หากต้องการเข้าใช้งาน กรุณาอนุญาตการเข้าถึงข้อมูล หรือเข้าสู่ระบบด้วยอีเมลและรหัสผ่าน'
            : 'ไม่สามารถเข้าสู่ระบบผ่าน RVC-ONE ได้ กรุณาลองใหม่อีกครั้ง', $error === 'access_denied' ? 'success' : 'error');
        redirect('login');
    }

    /** POST: verify the token with RVC-ONE, then sign the user in. */
    public function callback(): void
    {
        $expected = (string) ($_SESSION['oa_state'] ?? $_COOKIE[self::STATE_COOKIE] ?? '');
        unset($_SESSION['oa_state']);
        $this->stateCookie('', time() - 3600);

        $state    = $_POST['state'] ?? '';
        $tokenId  = $_POST['token_id'] ?? '';
        $tokenKey = $_POST['token_key'] ?? '';
        if (!is_string($state) || !is_string($tokenId) || !is_string($tokenKey)) {
            $this->fail(400, 'คำขอไม่ถูกต้อง');
        }

        // We started this login → the state must match. We did not and none was sent →
        // IdP-initiated login from the RVC-ONE workspace; token verification is the real gate.
        if ($expected !== '' ? !hash_equals($expected, $state) : $state !== '') {
            $this->fail(400, 'การเข้าสู่ระบบหมดอายุหรือไม่ถูกต้อง (state ไม่ตรงกัน) กรุณาเริ่มเข้าสู่ระบบใหม่อีกครั้ง');
        }

        if (!preg_match('/^\d+_\d+$/', $tokenId) || !preg_match('/^[0-9a-f]{64}$/i', $tokenKey)) {
            $this->fail(401, 'ข้อมูลยืนยันตัวตนจาก RVC-ONE ไม่ถูกต้อง');
        }

        try {
            $oaUser = OaClient::fromConfig()->verifyToken($tokenId, $tokenKey);
        } catch (OaException $e) {
            // message only — never the token values
            error_log('[rvc.arch] RVC-ONE verify_token failed: ' . $e->getMessage());
            $this->fail(401, 'ไม่สามารถติดต่อระบบ RVC-ONE เพื่อยืนยันตัวตนได้ในขณะนี้ กรุณาลองใหม่อีกครั้งภายหลัง');
        }
        if ($oaUser === null) {
            $this->fail(401, 'โทเคนเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุแล้ว (มีอายุ 5 นาที) กรุณาเข้าสู่ระบบใหม่อีกครั้ง');
        }

        $repo = new Repository();
        $user = $repo->findUserById($repo->upsertOaUser($oaUser)['id']);

        if ($user['status'] === 'pending') {
            $this->fail(403, 'บัญชีของคุณอยู่ระหว่างรอการอนุมัติจากผู้ดูแลระบบ');
        }
        if ($user['status'] !== 'approved') {
            $this->fail(403, 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ');
        }

        $intended = (string) ($_SESSION['_intended'] ?? '');
        unset($_SESSION['_intended']);
        Auth::loginUser($user, true);
        flash('ยินดีต้อนรับ ' . $user['name']);
        if ($intended !== '' && str_starts_with($intended, '/') && !str_starts_with($intended, '//')) {
            header('Location: ' . $intended);
            exit;
        }
        redirect(Auth::homeUrl());
    }

    private function fail(int $code, string $message): never
    {
        http_response_code($code);
        App::render('auth/sso_error', ['message' => $message], [
            'section' => 'auth', 'title' => 'เข้าสู่ระบบไม่สำเร็จ', 'bare' => true,
        ]);
        exit;
    }

    private function stateCookie(string $value, int $expires): void
    {
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        setcookie(self::STATE_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => App::basePath() . '/',
            'secure'   => $https,
            'httponly' => true,
            // None is required for the cross-site POST callback and only allowed with Secure
            'samesite' => $https ? 'None' : 'Lax',
        ]);
    }
}
