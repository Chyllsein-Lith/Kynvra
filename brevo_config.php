
<?php

require_once 'C:/xamp/secret/brevo_key.php';

if (!defined('BREVO_API_KEY')) {
    define('BREVO_API_KEY', BREVO_API_KEY_SECRET);
}

if (!defined('BREVO_SENDER_EMAIL')) {
    define('BREVO_SENDER_EMAIL', 'YOUR_VERIFIED_SENDER_EMAIL');
}

if (!defined('BREVO_SENDER_NAME')) {
    define('BREVO_SENDER_NAME', 'Kynvra');
}
