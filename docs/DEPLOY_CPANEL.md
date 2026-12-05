# cPanel deployment layout

Use a dedicated API subdomain. Keep all non-public PHP and configuration files outside the web document root.

```text
/home/CPANEL_USER/
├── testbox-auth-private/
│   ├── app/
│   ├── config/config.php
│   ├── database/schema.sql
│   └── storage/logs/
└── public_html/api/
    ├── index.php
    └── .htaccess
```

The public `index.php` discovers `/home/CPANEL_USER/testbox-auth-private` automatically. Do not upload `config.php`, `app/`, `database/` or `storage/` to `public_html`.

Set `base_path` to an empty string on the subdomain root. Enable SSL/AutoSSL and set `force_https` to `true`.
