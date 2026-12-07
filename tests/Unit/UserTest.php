<?php

namespace App\Tests\Unit;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testGuessesNamesFromTheSchoolAddress(): void
    {
        self::assertSame(['Lorenzo', 'De Macedo'], User::guessNamesFromEmail('lorenzo.de-macedo@isen-ouest.yncrea.fr'));
        self::assertSame(['Léa', 'Martin'], User::guessNamesFromEmail('léa.martin@isen-ouest.yncrea.fr'));
        self::assertSame(['Solo', ''], User::guessNamesFromEmail('solo@isen-ouest.yncrea.fr'));
    }

    public function testRolesAndSeats(): void
    {
        $user = new User(' Tom.Bernard@ISEN-ouest.yncrea.fr ');
        self::assertSame('tom.bernard@isen-ouest.yncrea.fr', $user->getEmail());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        $user->setIsAdmin(true)->setSeatsPerSlot(9);
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame(User::MAX_SEATS, $user->getSeatsPerSlot());
    }
}
