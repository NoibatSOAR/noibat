<?php

declare(strict_types=1);

const NEW_PASSWORD_MIN_BYTES = 12;
const PASSWORD_MAX_BYTES = 72;
const USERNAME_MAX_BYTES = 50;
const EMAIL_MAX_BYTES = 100;
const RECOVERY_TOKEN_MINUTES = 30;
const RECOVERY_RETRY_MINUTES = 5;

const CART_MAX_QUANTITY = 99;
const SHIPPING_NAME_MAX_CHARS = 100;
const SHIPPING_ADDRESS_MAX_CHARS = 300;
const SHIPPING_PHONE_MAX_CHARS = 24;
const SHIPPING_PHONE_MIN_DIGITS = 8;
const SHIPPING_PHONE_MAX_DIGITS = 15;
const SHIPPING_PHONE_PATTERN = '/^[+]?[0-9][0-9() -]*$/D';

const INQUIRY_SUBJECT_MAX_CHARS = 100;
const INQUIRY_MESSAGE_MAX_CHARS = 2000;

/** @param mixed $password */
function validNewPassword($password): bool
{
    return is_string($password)
        && strlen($password) >= NEW_PASSWORD_MIN_BYTES
        && strlen($password) <= PASSWORD_MAX_BYTES
        && strpos($password, "\0") === false;
}

function validAccountEmail(string $email): bool
{
    return strlen($email) <= EMAIL_MAX_BYTES && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * @param mixed $quantity
 * @return int|false
 */
function parseCartQuantity($quantity)
{
    return filter_var($quantity, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => CART_MAX_QUANTITY],
    ]);
}

function canCancelOrder(string $status, string $paymentStatus): bool
{
    return $status === 'pending' && $paymentStatus !== 'paid';
}
