<?php

declare(strict_types=1);

use Modules\Appointments\Consultations;
use Modules\Crm\FairHousing;
use Modules\Transactions\Models\Deal;

it('catches age and family wording in listing descriptions (QA 28 Dec BUG-094)', function (): void {
    expect(FairHousing::flags('Ideal for empty nesters or retirees. Perfect for a couple or seniors. Exclusive community.'))
        ->toContain('empty nesters')->toContain('retiree')->toContain('seniors')->toContain('perfect for a couple')->toContain('exclusive community')
        ->and(FairHousing::flags('Seniority-based HOA dues? No: a lovely 3 bed home near the park.'))->toBe([]);
});

it('tidies a stray comma at the end of an address (QA 28 Dec Story 7 #5, #6)', function (): void {
    expect(Deal::tidy('4512 Evergreen Street, '))->toBe('4512 Evergreen Street')
        ->and(Deal::tidy('12 Oak St., Apt 4'))->toBe('12 Oak St., Apt 4')
        ->and(Consultations::tidyAddress('4512  Evergreen Street,,'))->toBe('4512 Evergreen Street');
});

it('catches who a home is "for" a few words apart, but not single-story homes (QA 28 Dec BUG-094 retest)', function (): void {
    expect(FairHousing::flags('Perfect for retirees and a couple looking to downsize. Ideal for newlyweds or singles.'))
        ->toContain('retiree', 'newlyweds', 'for a couple', 'for singles')
        ->and(FairHousing::flags('Perfect for anyone who wants a single-story home with a single car garage.'))->toBe([]);
});
