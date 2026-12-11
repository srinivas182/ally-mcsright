<?php

declare(strict_types=1);

use Modules\Billing\Signup\LicenceCheck;
use Modules\Roster\Verification\ServiceVerifier;

/*
| Name check (Dec 2026): where the state's list gives the licensee's name, people sign up and join in that name. The
| forms show the name on the license next to what was typed, with a button to use it.
*/

beforeEach(function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date\n"
        ."BRK,0654321,\"DOE, JANE MARIE\",Active,2028-01-31\nSALE,0700001,\"O'NEIL-RAY, JOSÉ\",Active,2028-01-31\nSALE,0700002,SMITH,Active,2028-01-31\n");
});

it('reads the first and last name from the license list', function (): void {
    expect(ServiceVerifier::nameOnFile('TX', '654321'))->toBe(['first' => 'Jane', 'last' => 'Doe', 'display' => 'Jane Doe'])
        ->and(ServiceVerifier::nameOnFile('TX', '0700001')['display'])->toBe("José O'neil-Ray")
        ->and(ServiceVerifier::nameOnFile('TX', '0700002'))->toBeNull() // a surname only: nothing to compare
        ->and(ServiceVerifier::nameOnFile('TX', '0999999'))->toBeNull();
});

it('lets the license holder through by name, ignoring case, accents and middle names, and stops anyone else', function (): void {
    $check = fn (string $number, string $name): array => app(LicenceCheck::class)->check('TX', 'Texas', $number, $name);
    expect($check('0654321', 'Jane Doe')['error'])->toBeNull()
        ->and($check('0654321', 'jane marie doe')['error'])->toBeNull()
        ->and($check('0700001', 'Jose ONeil-Ray')['error'])->toBeNull()
        ->and($check('0654321', 'Janie Smith')['error'])->toBe('Texas license 0654321 is issued to Jane Doe. Your name must match your license: use Jane Doe, or tick "I go by a different name" if people know you by another name.')
        ->and($check('0654321', 'Janie Smith')['name_on_file'])->toBe(['first' => 'Jane', 'last' => 'Doe', 'display' => 'Jane Doe']);
    // No name in the list: let through, marked for HQ (or the broker) to check.
    expect($check('0700002', 'Sam Smith'))->toMatchArray(['error' => null, 'review' => true]);
});

it('gives the forms the name on a license, and nothing else', function (): void {
    $this->getJson('/licence-name?state=TX&number=0654321')->assertOk()->assertExactJson(['found' => true, 'first' => 'Jane', 'last' => 'Doe', 'display' => 'Jane Doe']);
    $this->getJson('/licence-name?state=TX&number=999')->assertOk()->assertExactJson(['found' => false]);
    $this->getJson('/licence-name?state=Texas&number=1')->assertUnprocessable();
});

it('lets people who go by another name through, keeping the license name as the legal name (broker feedback, Dec 2026)', function (): void {
    $check = fn (string $name): array => app(LicenceCheck::class)->check('TX', 'Texas', '0654321', $name, goesByOtherName: true);
    // Same last name (Janie for Jane): through, no check needed.
    expect($check('Janie Doe'))->toMatchArray(['error' => null, 'review' => false, 'legal_name' => 'Jane Doe'])
        ->and($check('Janie Doe')['notice'])->toBe("We'll show Janie Doe on your website and in your emails, and keep Jane Doe (the name on your license) as your legal name for taxes and records.");
    // A different last name too (a married name): through, marked for HQ or the broker to check.
    expect($check('Jane Smith'))->toMatchArray(['error' => null, 'review' => true, 'legal_name' => 'Jane Doe']);
    // The same name: nothing to keep.
    expect($check('Jane Doe'))->toMatchArray(['error' => null, 'legal_name' => null]);
});
