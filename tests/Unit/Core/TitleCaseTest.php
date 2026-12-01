<?php

declare(strict_types=1);

use Modules\Core\Support\TitleCase;

// OG1: page titles in Title Case; joining words small; capitals, numbers and units kept as written.
it('writes titles in Title Case', function (string $in, string $out): void {
    expect(TitleCase::apply($in))->toBe($out);
})->with([
    ['RightAlly: run your whole brokerage in one place', 'RightAlly: Run Your Whole Brokerage in One Place'],
    ['Buying your first home in Round Rock | Acme Realty', 'Buying Your First Home in Round Rock | Acme Realty'],
    ['What is my home worth? a guide for sellers', 'What Is My Home Worth? A Guide for Sellers'],
    ['CRM and AI help for US brokerages', 'CRM and AI Help for US Brokerages'],
    ['Selling a home in Austin: step-by-step', 'Selling a Home in Austin: Step-by-Step'],
    ['12 Oak St, Austin, TX 78701 | $400,000 | 4 bd, 2 ba, 1,700 sq ft', '12 Oak St, Austin, TX 78701 | $400,000 | 4 bd, 2 ba, 1,700 sq ft'],
    ['homes for sale in the woodlands', 'Homes for Sale in the Woodlands'],
]);

it('leaves Spanish titles in sentence case (QA4)', function (): void {
    expect(TitleCase::apply('Cómo vender su casa en Austin'))->toBe('Cómo vender su casa en Austin')
        ->and(TitleCase::apply('Precios para su correduría'))->toBe('Precios para su correduría')
        ->and(TitleCase::apply('buying a home in the heights'))->toBe('Buying a Home in the Heights');
});
