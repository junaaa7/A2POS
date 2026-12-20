<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Kode Verifikasi Registrasi A2POS</title>
</head>
<body style="margin:0;padding:0;background-color:#F8FAFC;font-family:'Plus Jakarta Sans',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1E293B;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F8FAFC;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:520px;background-color:#FFFFFF;border-radius:20px;border:1px solid #E2E8F0;overflow:hidden;box-shadow:0 4px 16px rgba(15,23,42,0.05);">
          <!-- Header -->
          <tr>
            <td style="background-color:#4F46E5;padding:26px 28px;text-align:center;">
              <div style="display:inline-block;background-color:#FFFFFF;color:#0F172A;font-weight:800;font-size:18px;letter-spacing:0.5px;padding:8px 18px;border-radius:12px;">
                A2<span style="color:#0284C7;">POS</span>
              </div>
              <p style="margin:12px 0 0;color:#E0E7FF;font-size:13px;font-weight:600;letter-spacing:0.3px;">
                Verifikasi Pendaftaran Akun Toko Baru
              </p>
            </td>
          </tr>

          <!-- Body -->
          <tr>
            <td style="padding:28px 28px 24px;">
              <p style="margin:0 0 12px;font-size:15px;font-weight:700;color:#0F172A;">
                Halo, {{ $ownerName }}!
              </p>
              <p style="margin:0 0 18px;font-size:14px;line-height:1.65;color:#475569;">
                Terima kasih telah mendaftarkan usaha <strong style="color:#0F172A;">{{ $storeName }}</strong> di <strong>A2POS</strong>. Gunakan kode verifikasi (OTP) berikut untuk mengaktifkan akun toko Anda:
              </p>

              <!-- OTP Box -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0;">
                <tr>
                  <td align="center" style="background-color:#EEF2FF;border:2px dashed #818CF8;border-radius:16px;padding:22px 16px;">
                    <p style="margin:0 0 6px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1.5px;color:#4338CA;">
                      Kode Verifikasi 6 Digit
                    </p>
                    <p style="margin:0;font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,Courier,monospace;font-size:36px;font-weight:800;letter-spacing:10px;color:#1E1B4B;line-height:1.2;">
                      {{ $otpCode }}
                    </p>
                  </td>
                </tr>
              </table>

              <p style="margin:0 0 16px;font-size:13px;line-height:1.6;color:#475569;text-align:center;">
                Kode ini berlaku selama <strong style="color:#0F172A;">{{ $expiresInMinutes }} menit</strong> sejak email ini dikirim dan hanya dapat digunakan satu kali.
              </p>

              <!-- Security Warning -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:20px;">
                <tr>
                  <td style="background-color:#FFFBEB;border:1px solid #FDE68A;border-radius:12px;padding:12px 14px;">
                    <p style="margin:0;font-size:12px;line-height:1.55;color:#92400E;">
                      <strong>Peringatan Keamanan:</strong> Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari tim A2POS. Jika Anda tidak merasa melakukan pendaftaran, abaikan email ini.
                    </p>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style="background-color:#F8FAFC;border-top:1px solid #E2E8F0;padding:16px 28px;text-align:center;">
              <p style="margin:0;font-size:11px;color:#94A3B8;line-height:1.5;">
                Email ini dikirim secara otomatis oleh sistem A2POS. Mohon tidak membalas email ini.<br />
                &copy; {{ date('Y') }} A2POS Point of Sale
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
