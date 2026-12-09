<?php

/*
| Email templates and install automations send with their OWN mail account,
| separate from the support notifications and ticket replies (MAIL_*).
|
|   AUTOMATION_BREVO_API_KEY   a Brevo API key for these emails
|   AUTOMATION_FROM_ADDRESS    a sender or domain verified in that Brevo account
|   AUTOMATION_FROM_NAME       shown as the sender (default "Team BRIX")
|   AUTOMATION_REPLY_TO        where replies go (default: the from address)
|
| Until the key and the from address are set, nothing is sent: due emails
| wait in the queue and the Automations page says what is missing.
*/

return [
    'mailer' => env('AUTOMATION_MAILER', 'automation'),
    'from_address' => env('AUTOMATION_FROM_ADDRESS'),
    'from_name' => env('AUTOMATION_FROM_NAME', 'Team BRIX'),
    'reply_to' => env('AUTOMATION_REPLY_TO'),
];
