#!/bin/sh
# A P-256 pair for ES256 in var/jwt/, made only when there is none. Not
# lexik:jwt:generate-keypair: for ES256 it makes a secp256k1 key, which standard verifiers refuse.
# An encrypted private key is read with AJAJAJ_JWT_PASSPHRASE from the process environment.
set -eu

directory="$(dirname "$0")/../var/jwt"
mkdir -p -m 700 "$directory"
umask 077

if [ ! -s "$directory/private.pem" ]; then
    openssl ecparam -name prime256v1 -genkey -noout | openssl pkcs8 -topk8 -nocrypt -out "$directory/private.pem"
    rm -f "$directory/public.pem"
fi

if [ ! -s "$directory/public.pem" ]; then
    AJAJAJ_JWT_PASSPHRASE="${AJAJAJ_JWT_PASSPHRASE:-}" \
        openssl pkey -in "$directory/private.pem" -passin env:AJAJAJ_JWT_PASSPHRASE -pubout -out "$directory/public.pem"
fi
