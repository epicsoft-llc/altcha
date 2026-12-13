<?php

// Configuration of the ALTCHA service, PHP edition. Copy this file to altcha-config.php next to the directory the
// edition was cloned or unpacked into - outside that directory, so an update never touches it - or point the
// environment variable ALTCHA_CONFIG at it. Only `sites` and, for /submit, `mail` are needed; everything else shows
// its default. The reference is docs/php.md.

return [
    // Spent challenges and rate limits; relative to this file. Keep it outside every document root.
    'dataDir' => 'altcha-data',

    // Without `secret` or `secretFile`, a secret is generated on the first request and kept in dataDir as `secret`.
    // Set one of them to share challenges with another instance: at least 32 characters.
    // 'secret' => '',
    // 'secretFile' => '',

    // 'auto' takes SQLite when PDO has it, otherwise a JSON file in dataDir.
    'store' => 'auto',

    'altcha' => [
        'algorithm' => 'PBKDF2/SHA-256',
        'cost' => 5000,
        'counterMin' => 5000,
        'counterMax' => 10000,
        'expires' => 600,
    ],

    // Per client address and hour; 0 switches a limit off.
    'rate' => [
        'challengePerIp' => 60,
        'submitPerIp' => 10,
        'verifyPerIp' => 3600,
    ],

    'maxBodyBytes' => 32768,
    'honeypotField' => 'website',

    // Number of proxies in front of PHP that append to X-Forwarded-For; 0 trusts none.
    'trustProxy' => 0,

    // How a verified form is mailed - null switches /submit off.
    'mail' => [
        // 'mail' hands the message to the host's sendmail through PHP's mail(), 'smtp' sends it to an SMTP server
        'transport' => 'mail',
        'from' => 'forms@example.com',
        'fromName' => 'Forms of example.com',
        // only for 'smtp':
        // 'host' => 'smtp.example.com',
        // 'port' => 587,
        // 'security' => 'starttls',   // 'starttls', 'tls' (port 465) or 'none' for a relay on the same host
        // 'tlsServername' => '',      // the name in the server's certificate, when it differs from host
        // 'username' => '',
        // 'password' => '',           // or 'passwordFile' => 'smtp-password.txt'
        // 'helo' => 'altcha',
        // 'timeout' => 20,
    ],

    'sites' => [
        [
            // part of every challenge: renaming a site invalidates the challenges already handed out for it
            'name' => 'example',
            'origins' => ['https://example.com', 'https://www.example.com'],
            // switches /submit on for this site
            'recipient' => 'office@example.com',
            'subjectPrefix' => '[example.com]',
            'submitPerHour' => 200,
            // for forms sent without JavaScript - pages on one of the origins
            'successUrl' => '',
            'errorUrl' => '',
            'enabled' => true,
        ],
    ],
];
