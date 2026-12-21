<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f5f6fb;font-family:Arial,Helvetica,sans-serif;color:#1f2340">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px">
    <tr><td>
      <p style="font-size:18px;font-weight:bold;margin:0 0 16px">TaxSaathi AI</p>
      <p style="margin:0 0 8px">{{ $name !== '' ? 'Hi ' . $name . ',' : 'Hi,' }}</p>
      <p style="margin:0 0 16px">
        @if ($purpose === 'reset')
          Use this code to reset your password:
        @else
          Use this code to verify your email:
        @endif
      </p>
      <p style="font-size:32px;letter-spacing:8px;font-weight:bold;margin:0 0 16px">{{ $code }}</p>
      <p style="margin:0 0 16px;color:#5b6079">The code is valid for {{ $minutes }} minutes. Do not share it with anyone — TaxSaathi will never ask for it.</p>
      <hr style="border:none;border-top:1px solid #e6e8f0;margin:16px 0">
      <p style="margin:0 0 8px">
        @if ($purpose === 'reset')
          पासवर्ड बदलने के लिए यह कोड डालें:
        @else
          अपना ईमेल वेरिफ़ाई करने के लिए यह कोड डालें:
        @endif
        <b>{{ $code }}</b>
      </p>
      <p style="margin:0;color:#5b6079">यह कोड {{ $minutes }} मिनट तक मान्य है। इसे किसी से साझा न करें।</p>
      <p style="margin:16px 0 0;color:#9a9eb5;font-size:12px">If you did not ask for this code, you can ignore this email. / अगर आपने यह कोड नहीं माँगा था, तो इस ईमेल को अनदेखा करें।</p>
    </td></tr>
  </table>
</body>
</html>
