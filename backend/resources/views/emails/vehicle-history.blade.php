<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Hoja de vida - {{ $vehicle->plate }}</title>
</head>
<body style="margin:0;padding:24px;background:#f1f1f0;font-family:Arial,Helvetica,sans-serif;color:#091d36;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="padding:28px 32px;background:#091d36;color:#ffffff;">
                <p style="margin:0;font-size:13px;letter-spacing:0.08em;text-transform:uppercase;color:#c2d2e9;">{{ $appName }} Auto</p>
                <h1 style="margin:8px 0 0;font-size:22px;line-height:1.3;">Hoja de vida del vehículo</h1>
            </td>
        </tr>
        <tr>
            <td style="padding:28px 32px;font-size:15px;line-height:1.6;">
                <p style="margin:0 0 12px;">Hola {{ $ownerName }},</p>
                <p style="margin:0 0 12px;">
                    Adjuntamos la hoja de vida en PDF de tu
                    <strong>{{ $vehicle->brand }} {{ $vehicle->model }} {{ $vehicle->year }}</strong>
                    con placa <strong>{{ $vehicle->plate }}</strong>.
                </p>
                <p style="margin:0;color:#4d607f;font-size:13px;">
                    Documento generado automáticamente por {{ $appName }} a partir de tus registros.
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
