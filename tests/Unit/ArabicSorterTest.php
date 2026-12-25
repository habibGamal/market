<?php

use App\Support\ArabicSorter;

test('normalizes arabic variants, diacritics, tatweel, and whitespace', function () {
    expect(ArabicSorter::normalize('  أَرْزٌــ  '))->toBe('ارز');
    expect(ArabicSorter::normalize('إندومي'))->toBe('اندومي');
    expect(ArabicSorter::normalize('آيس كريم'))->toBe('ايس كريم');
    expect(ArabicSorter::normalize('ٱختبار'))->toBe('اختبار');
    expect(ArabicSorter::normalize('مكرونة   إيطالية'))->toBe('مكرونه ايطاليه');
    expect(ArabicSorter::normalize('شاي   أحمر  '))->toBe('شاي احمر');
    expect(ArabicSorter::normalize('مستشفى'))->toBe('مستشفي');
});

test('sorts arabic alef variants correctly including madda above alef', function () {
    $items = collect([
        ['id' => 1, 'name' => 'شاي'],
        ['id' => 2, 'name' => 'آيس كريم'],
        ['id' => 3, 'name' => 'بسكويت'],
        ['id' => 4, 'name' => 'إندومي'],
        ['id' => 5, 'name' => 'أرز'],
    ]);

    $sorted = ArabicSorter::sortCollection(
        $items,
        fn (array $item) => $item['name'],
        fn (array $item) => $item['id']
    );

    expect($sorted->pluck('name')->all())->toBe([
        'أرز',
        'إندومي',
        'آيس كريم',
        'بسكويت',
        'شاي',
    ]);
    // Verify original collection was not mutated and result is re-indexed
    expect($items->pluck('name')->all())->toBe([
        'شاي',
        'آيس كريم',
        'بسكويت',
        'إندومي',
        'أرز',
    ]);
    expect($sorted->keys()->all())->toBe([0, 1, 2, 3, 4]);
});

test('applies natural numeric collation and deterministic tie-breaker', function () {
    $items = collect([
        ['id' => 30, 'name' => 'منتج 10'],
        ['id' => 20, 'name' => 'منتج 2'],
        ['id' => 15, 'name' => 'أرز'],
        ['id' => 5, 'name' => 'ارز'],
    ]);

    $sorted = ArabicSorter::sortCollection(
        $items,
        fn (array $item) => $item['name'],
        fn (array $item) => $item['id']
    );

    expect($sorted->pluck('id')->all())->toBe([5, 15, 20, 30]);
    expect(ArabicSorter::compare('منتج 2', 'منتج 10'))->toBeLessThan(0);
    expect(ArabicSorter::compare('أرز', 'ارز'))->toBe(0);
});
