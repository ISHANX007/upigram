<?php
// Example only. The setup wizard (install.php) writes the real app/config.php for you,
// with a random app_key. Never commit app/config.php: it holds the key that encrypts
// your bot token and mail passwords.
return [
    'data_dir' => '/home/USER/upigram-data-xxxxxx', // a folder outside public_html when possible
    'db_file' => 'upigram-xxxxxx.sqlite',
    'app_key' => 'base64 of 32 random bytes',
    'installed_at' => 0,
];
