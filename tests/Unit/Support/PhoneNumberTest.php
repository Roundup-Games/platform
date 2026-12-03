<?php

use App\Support\PhoneNumber;

// Proves propaganistas/laravel-phone on this stack (M086/S06-T01, D364) and
// pins the contract every later caller relies on: any way a German writes a
// German number collapses to one stored E.164 value, a foreign number is
// accepted by its own country code, and anything that is not a number yields
// null instead of an exception. Pure library calls — no database, no HTTP
// (the Unit/Support wiring fails the file on any DB write).

it('stores every way of writing a German mobile number as the same E.164 value', function (string $input) {
    expect(PhoneNumber::normalize($input))->toBe('+4915123456789');
})->with([
    'national' => ['0151 23456789'],
    'international' => ['+49 151 23456789'],
    '0049 prefix' => ['0049 151 23456789'],
]);

it('stores every way of writing a German landline number as the same E.164 value', function (string $input) {
    expect(PhoneNumber::normalize($input))->toBe('+49301234567')
        ->and(PhoneNumber::isValid($input))->toBeTrue();
})->with([
    'national' => ['030 1234567'],
    'international' => ['+49 30 1234567'],
    '0049 prefix' => ['0049 30 1234567'],
    '(0) convention' => ['+49 (0)30 1234567'],
]);

it('accepts a foreign number by its own country code with Germany as the default', function () {
    expect(PhoneNumber::normalize('+43 1 234567'))->toBe('+431234567')
        ->and(PhoneNumber::normalize('+41 44 1234567'))->toBe('+41441234567');
});

it('rejects input that is not a phone number instead of throwing', function (?string $input) {
    expect(PhoneNumber::normalize($input))->toBeNull()
        ->and(PhoneNumber::isValid($input))->toBeFalse();
})->with([
    'letters' => ['abc'],
    'digits with letters the library would read as keypad digits' => ['030-abc'],
    'digits followed by letters' => ['123abc'],
    'too short to be a number' => ['123'],
    'emergency short code' => ['110'],
    'unknown country code' => ['+999 1234567'],
    'too long' => ['030 12345678901234567890'],
    'empty' => [''],
    'whitespace only' => ['   '],
    'null' => [null],
]);

it('drops a trailing extension marker instead of refusing the number', function () {
    expect(PhoneNumber::normalize('030 1234567 x'))->toBe('+49301234567')
        ->and(PhoneNumber::normalize('030 1234567 ext. 42'))->toBe('+49301234567');
});

it('shows a German number in national form', function () {
    expect(PhoneNumber::format('+49301234567'))->toBe('030 1234567')
        ->and(PhoneNumber::format('+4915123456789'))->toBe('01512 3456789');
});

it('shows a foreign number in international form', function () {
    expect(PhoneNumber::format('+431234567'))->toBe('+43 1 234567')
        ->and(PhoneNumber::format('+41441234567'))->toBe('+41 44 123 45 67');
});

it('formats a stored value that is not a number to null', function (?string $stored) {
    expect(PhoneNumber::format($stored))->toBeNull();
})->with([
    'null' => [null],
    'letters' => ['abc'],
    'empty' => [''],
]);

it('shows a number in a form a visitor can type back in', function () {
    expect(PhoneNumber::normalize(PhoneNumber::format('+49301234567')))->toBe('+49301234567')
        ->and(PhoneNumber::normalize(PhoneNumber::format('+431234567')))->toBe('+431234567');
});

it('gives a German mobile number as the placeholder example', function () {
    $example = PhoneNumber::example();

    expect($example)->toStartWith('0')
        ->and(PhoneNumber::normalize($example))->toStartWith('+49')
        ->and(PhoneNumber::isValid($example))->toBeTrue();
});

it('honors the country and type asked for in the placeholder example', function () {
    $landline = PhoneNumber::example('DE', 'fixed_line');

    expect(PhoneNumber::normalize($landline))->toStartWith('+49')
        ->and($landline)->not->toBe(PhoneNumber::example())
        ->and(PhoneNumber::normalize(PhoneNumber::example('AT'), 'AT'))->toStartWith('+43');
});

it('gives an empty example for a region the library does not know', function () {
    expect(PhoneNumber::example('ZZ'))->toBe('');
});

it('refuses a type name that is not a phone number type', function () {
    expect(fn () => PhoneNumber::example('DE', 'carrier-pigeon'))
        ->toThrow(InvalidArgumentException::class);
});
