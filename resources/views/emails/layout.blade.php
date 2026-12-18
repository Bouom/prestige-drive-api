<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title') - Louer un Chauffeur Prestige</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.6;
            color: #1f2937;
            margin: 0;
            padding: 0;
            background-color: #f4f4f5;
        }
        .container {
            max-width: 600px;
            margin: 20px auto;
            background-color: #ffffff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            border: 1px solid #e5e7eb;
        }
        .header {
            background: linear-gradient(135deg, #DC2626 0%, #991B1B 100%);
            color: #ffffff;
            padding: 30px 20px;
            text-align: center;
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
            font-weight: 700;
            letter-spacing: 0.3px;
        }
        .content {
            padding: 30px 24px;
        }
        .greeting {
            font-size: 18px;
            margin-bottom: 20px;
            color: #111827;
            font-weight: 600;
        }
        .button {
            display: inline-block;
            padding: 12px 30px;
            background: #DC2626;
            color: #ffffff !important;
            text-decoration: none;
            border-radius: 6px;
            font-weight: 600;
            margin: 20px 0;
            font-size: 14px;
        }
        .button:hover {
            background: #B91C1C;
        }
        .info-box {
            background-color: #fef2f2;
            border-left: 4px solid #DC2626;
            padding: 16px;
            margin: 20px 0;
            border-radius: 6px;
        }
        .info-row {
            margin: 8px 0;
        }
        .info-label {
            font-weight: 600;
            color: #4b5563;
            display: inline-block;
            min-width: 140px;
        }
        .info-value {
            color: #111827;
        }
        .footer {
            background-color: #f9fafb;
            padding: 24px 20px;
            text-align: center;
            font-size: 13px;
            color: #6b7280;
            border-top: 1px solid #e5e7eb;
        }
        .footer a {
            color: #DC2626;
            text-decoration: none;
            font-weight: 500;
        }
        .divider {
            height: 1px;
            background-color: #e5e7eb;
            margin: 20px 0;
        }
        .text-muted {
            color: #6b7280;
            font-size: 13px;
            line-height: 1.5;
        }
        .text-center {
            text-align: center;
        }
        .mt-20 {
            margin-top: 20px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div style="margin-bottom: 14px; text-align: center;">
                <a href="{{ config('app.frontend_url') }}" target="_blank" style="display: inline-block; text-decoration: none;">
                    <img src="{{ config('lcp.company.logo_url', 'https://louerunchauffeurprestige.com/public/img/logo.jpg') }}" alt="Louer un Chauffeur Prestige" style="max-height: 70px; height: auto; max-width: 220px; border-radius: 8px; display: inline-block; vertical-align: middle; background-color: #ffffff; padding: 4px; box-shadow: 0 4px 6px rgba(0,0,0,0.15);">
                </a>
            </div>
            <h1>Louer un Chauffeur Prestige</h1>
            <p style="margin: 6px 0 0 0; opacity: 0.95; font-size: 14px; font-weight: 500;">Location de chauffeur sans véhicule</p>
        </div>

        <div class="content">
            @yield('content')
        </div>

        <div class="footer">
            <div style="margin-bottom: 10px;">
                <img src="{{ config('lcp.company.logo_url', 'https://louerunchauffeurprestige.com/public/img/logo.jpg') }}" alt="Louer un Chauffeur Prestige" style="height: 28px; width: auto; opacity: 0.85; vertical-align: middle;">
            </div>
            <p style="margin: 0 0 8px 0;"><strong>Louer un Chauffeur Prestige</strong> — Location de chauffeur sans véhicule</p>
            <p class="text-muted" style="margin: 0 0 8px 0;">
                Ce message est automatique, merci de ne pas y répondre.<br>
                Pour toute question, contactez-nous à <a href="mailto:contact@louerunchauffeurprestige.com">contact@louerunchauffeurprestige.com</a>
            </p>
            <p class="text-muted" style="margin: 0;">
                &copy; {{ date('Y') }} Louer un Chauffeur Prestige. Tous droits réservés.
            </p>
        </div>
    </div>
</body>
</html>
