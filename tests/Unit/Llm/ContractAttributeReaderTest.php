<?php

declare(strict_types=1);

use ControLlm\Attributes\Description;
use ControLlm\Application\Schema\ContractAttributeReader;
use Spatie\LaravelData\Data;

final class ContractAttributeReaderFixtureNested extends Data
{
    public function __construct(
        #[Description('вложенное поле с описанием.')]
        public string $inner,
    ) {}
}

final class ContractAttributeReaderFixtureRoot extends Data
{
    public function __construct(
        #[Description('поле с описанием.')]
        public string $described,
        public ?string $bare = null,
    ) {}
}

test('отдаёт описание для свойства с атрибутом Description', function (): void {
    $reader = new ContractAttributeReader;

    expect($reader->descriptions(ContractAttributeReaderFixtureRoot::class))
        ->toBe(['described' => 'поле с описанием.']);
});

test('свойство без атрибутов не несёт ключа — не пустую строку и не исключение', function (): void {
    $reader = new ContractAttributeReader;

    expect($reader->descriptions(ContractAttributeReaderFixtureRoot::class))->not->toHaveKey('bare');
});

test('вложенный контракт читается тем же ридером независимо от корня', function (): void {
    $reader = new ContractAttributeReader;

    expect($reader->descriptions(ContractAttributeReaderFixtureNested::class))
        ->toBe(['inner' => 'вложенное поле с описанием.']);
});
