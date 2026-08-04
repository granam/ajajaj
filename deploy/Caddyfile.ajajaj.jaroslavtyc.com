# Caddy v1 syntax, matching the other site blocks on this server. v1 is long EOL, but
# upgrading it means rewriting every existing site — a separate, deliberate project.
# Install to /etc/caddy/Caddyfile.ajajaj.jaroslavtyc.com and add to /etc/caddy/Caddyfile:
#
#     import Caddyfile.ajajaj.jaroslavtyc.com

http://ajajaj.jaroslavtyc.com {
    redir https://ajajaj.jaroslavtyc.com{uri}
}

https://ajajaj.jaroslavtyc.com {
    tls mail@jaroslavtyc.com
    header / Strict-Transport-Security "max-age=31536000; includeSubDomains; preload"
    gzip

    # The app publishes only on loopback; this is the sole route in from outside.
    # "transparent" preserves Host and X-Forwarded-* so Symfony generates correct
    # absolute URLs instead of ones pointing at localhost:19080.
    proxy / localhost:19080 {
        transparent
    }

    log /var/www/access_logs/ajajaj.jaroslavtyc.com.access.log
    errors /var/www/access_logs/ajajaj.jaroslavtyc.com.errors.log
}
