-- Initial reference data and configurable defaults.

INSERT OR IGNORE INTO tlds (tld, rdap_url, whois_server, enabled, created_at, updated_at) VALUES
    ('com', 'https://rdap.verisign.com/com/v1/', 'whois.verisign-grs.com', 1, strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('net', 'https://rdap.verisign.com/net/v1/', 'whois.verisign-grs.com', 1, strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('org', 'https://rdap.publicinterestregistry.org/rdap/', 'whois.pir.org', 1, strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('dev', 'https://pubapi.registry.google/rdap/', NULL, 1, strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('ru',  NULL, 'whois.tcinet.ru', 1, strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now'));

INSERT OR IGNORE INTO sources (name, type, url, description, enabled, is_discovery, config, created_at, updated_at) VALUES
    ('Registry RDAP', 'rdap', 'https://data.iana.org/rdap/dns.json',
     'RDAP-адаптер реестров. Использует IANA bootstrap и переопределения RDAP URL в настройках доменных зон.',
     1, 0, '{"adapter":"rdap"}', strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('Registry WHOIS', 'whois', NULL,
     'WHOIS-адаптер (порт 43) для зон без публичного RDAP, например .ru.',
     1, 0, '{"adapter":"whois"}', strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('Tranco Top 1M', 'dataset', 'https://tranco-list.eu/top-1m.csv.zip',
     'Публичный рейтинг популярных доменов Tranco. Служит источником кандидатов для проверки сроков регистрации, а не полным списком истекающих доменов.',
     1, 1, '{"format":"tranco_zip","limit":1000,"check_limit":20}', strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('Majestic Million', 'dataset', 'https://downloads.majestic.com/majestic_million.csv',
     'Публичный список Million. По умолчанию выключен, так как это альтернативный источник кандидатов.',
     0, 1, '{"format":"csv","domain_column":2,"has_header":true,"limit":1000,"check_limit":20}', strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('Custom domain list', 'list', NULL,
     'Подключаемый список доменов по HTTP(S): plain text или CSV. URL и формат задаются в настройках источника.',
     0, 1, '{"format":"plain","domain_column":0,"limit":1000,"check_limit":20}', strftime('%Y-%m-%dT%H:%M:%SZ','now'), strftime('%Y-%m-%dT%H:%M:%SZ','now'));

INSERT OR IGNORE INTO settings (key, value, updated_at) VALUES
    ('monitor_enabled', '1', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_paused', '0', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_gt90_days', '7', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_30_90_days', '2', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_7_30_days', '1', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_lt7_days', '0.25', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_expired_days', '2', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_unknown_hours', '12', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('monitor_interval_available_days', '7', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('expiry_warning_days', '30', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('check_retry_base_minutes', '15', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('check_retry_max_attempts', '5', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('worker_poll_seconds', '20', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('worker_batch_size', '3', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('discovery_default_limit', '1000', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('discovery_check_limit', '20', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('rate_limit_check_per_minute', '30', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('rate_limit_api_per_minute', '60', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('admin_login_attempts', '10', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('admin_login_window_minutes', '15', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('rdap_timeout_seconds', '15', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('whois_timeout_seconds', '15', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('dns_timeout_seconds', '5', strftime('%Y-%m-%dT%H:%M:%SZ','now')),
    ('app_version', '1.0.0', strftime('%Y-%m-%dT%H:%M:%SZ','now'));
