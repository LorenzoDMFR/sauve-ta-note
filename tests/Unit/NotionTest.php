<?php

namespace App\Tests\Unit;

use App\Entity\Notion;
use App\Entity\Subject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotionTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sameNotions(): iterable
    {
        yield 'case, accents and plural' => ['Les listes chaînées', 'liste chainee'];
        yield 'small words' => ['Loi de Bernoulli', 'loi bernoulli'];
        yield 'word order' => ['Espérance et variance', 'variance, espérance'];
        yield 'punctuation and spaces' => ['  Allocation   dynamique (malloc) ', 'allocation-dynamique malloc'];
        yield 'plural in x' => ['Signaux', 'signau'];
    }

    #[DataProvider('sameNotions')]
    public function testWritingsOfTheSameNotionGiveTheSameKey(string $a, string $b): void
    {
        self::assertSame(Notion::normalize($a), Notion::normalize($b));
    }

    public function testDifferentNotionsKeepDifferentKeys(): void
    {
        self::assertNotSame(Notion::normalize('Pointeurs'), Notion::normalize('Pointeurs de fonction'));
        self::assertNotSame(Notion::normalize('Loi binomiale'), Notion::normalize('Loi de Poisson'));
        self::assertSame('de la', Notion::normalize('De la'), 'only small words: they are kept');
    }

    public function testTheNameIsCleanedAndCapitalized(): void
    {
        $notion = new Notion(new Subject('Langage C'), '  pointeurs   de fonction ');
        self::assertSame('Pointeurs de fonction', $notion->getName());
        self::assertSame('fonction pointeur', $notion->getNormalizedKey());

        $notion->rename('équations différentielles');
        self::assertSame('Équations différentielles', $notion->getName());
    }
}
