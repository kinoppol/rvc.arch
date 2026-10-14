<?php
/** @var string $message */
?>
<div style="min-height:100vh;display:grid;place-items:center;padding:24px;background:linear-gradient(160deg, color-mix(in srgb, var(--primary) 12%, var(--bg)), var(--bg))">
  <div style="width:100%;max-width:420px;text-align:center">
    <div style="width:52px;height:52px;border-radius:13px;background:var(--danger-soft);color:var(--danger);display:grid;place-items:center;font-weight:700;font-size:24px;margin:0 auto 14px">!</div>
    <div style="font-weight:700;font-size:19px">เข้าสู่ระบบผ่าน RVC-ONE ไม่สำเร็จ</div>
    <div style="background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:22px;box-shadow:var(--shadow-lg);margin-top:18px;font-size:14px;line-height:1.7;color:var(--text)"><?= h($message) ?></div>
    <div style="display:flex;gap:10px;justify-content:center;margin-top:18px;flex-wrap:wrap">
      <a href="<?= h(url('sso/login')) ?>" style="background:var(--primary);color:#fff;border-radius:11px;padding:11px 18px;font-weight:600;font-size:14px;text-decoration:none">ลองเข้าสู่ระบบอีกครั้ง</a>
      <a href="<?= h(url('login')) ?>" style="border:1px solid var(--border);color:var(--text);border-radius:11px;padding:11px 18px;font-weight:600;font-size:14px;text-decoration:none">ใช้อีเมลและรหัสผ่าน</a>
    </div>
  </div>
</div>
