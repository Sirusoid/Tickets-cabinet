<?php

function payment_customer_email_valid(string $email): bool
{
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $parts = explode('@', $email);
    if (count($parts) !== 2 || strlen($parts[0]) > 64) {
        return false;
    }

    return (bool)preg_match(
        '~\A[a-z0-9!#$%&\'*+/=?^_\x60{|}\x7e-]+(?:\.[a-z0-9!#$%&\'*+/=?^_\x60{|}\x7e-]+)*@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z~iD',
        $email
    );
}
