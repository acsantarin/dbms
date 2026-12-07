<?php
// ============================================================
// EMAIL SETTINGS FOR THE "EMAIL" BUTTON ON THE DOCUMENTS PAGE
// ============================================================
//
// 1. Make a COPY of this file and name the copy:   mail_config.php
//    (keep it in this same folder: includes/)
// 2. Fill in the copy (not this example file).
// 3. Keep mail_config.php private - it contains an email password.
//
// USING GMAIL (free):
//   - Turn on 2-Step Verification for the Gmail account.
//   - Google Account > Security > "App passwords" > create one.
//   - Put that 16-letter app password below (NOT your normal password).
//
// Until mail_config.php exists and is filled in, the Email button
// shows a message saying that email is not set up yet.
// ============================================================
return [
    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'encryption' => 'tls',                  // 'tls' for port 587, 'ssl' for port 465
    'username'   => 'yani9604san@gmail.com',
    'password'   => 'oysggtqkmprnfpaa',
    'from_email' => '',                      // empty = use the username above
    'from_name'  => 'Barangay Taclobo',
];
