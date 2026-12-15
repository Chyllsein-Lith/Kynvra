
<?php
require_once __DIR__ . '/brevo_config.php';

function sendKynvraOtpEmail(string $recipientEmail, string $recipientName, string $otp): array
{
    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'message' => 'PHP cURL is not enabled.'
        ];
    }

    if (
        !defined('BREVO_API_KEY') ||
        !defined('BREVO_SENDER_EMAIL') ||
        !defined('BREVO_SENDER_NAME') ||
        trim(BREVO_API_KEY) === '' ||
        trim(BREVO_SENDER_EMAIL) === ''
    ) {
        return [
            'success' => false,
            'message' => 'Brevo configuration is incomplete.'
        ];
    }

    $safeName = htmlspecialchars(
        $recipientName !== '' ? $recipientName : 'there',
        ENT_QUOTES,
        'UTF-8'
    );

    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');

    $payload = [
        'sender' => [
            'name' => BREVO_SENDER_NAME,
            'email' => BREVO_SENDER_EMAIL
        ],
        'to' => [[
            'email' => $recipientEmail,
            'name' => $recipientName !== '' ? $recipientName : $recipientEmail
        ]],
        'subject' => 'Your Kynvra verification code',
        'textContent' =>
            "Hello {$recipientName},\n\n" .
            "Your Kynvra verification code is: {$otp}\n\n" .
            "This code expires in 10 minutes.",
        'htmlContent' =>
            '<html><body style="font-family:Arial,sans-serif">' .
            '<h2>Verify your Kynvra email</h2>' .
            '<p>Hello ' . $safeName . ',</p>' .
            '<p>Your verification code is:</p>' .
            '<h1>' . $safeOtp . '</h1>' .
            '<p>This code expires in 10 minutes.</p>' .
            '</body></html>'
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'api-key: ' . BREVO_API_KEY,
            'content-type: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25
    ]);

    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($responseBody === false) {
        error_log('Brevo cURL error: ' . $curlError);

        return [
            'success' => false,
            'message' => 'Connection error: ' . $curlError
        ];
    }

    $responseData = json_decode($responseBody, true);

    if ($httpCode < 200 || $httpCode >= 300) {

        // Log details privately; never log the API key or OTP.
        error_log(
            'Brevo API error HTTP ' . $httpCode . ': ' . $responseBody
        );

        $errorMessage = $responseData['message']
            ?? 'Unknown Brevo API error';

        return [
            'success' => false,
            'message' => 'Brevo HTTP ' . $httpCode . ': ' . $errorMessage
        ];
    }

    return [
        'success' => true,
        'message' => 'Verification email sent.'
    ];
}
