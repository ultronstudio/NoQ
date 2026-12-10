<?php

namespace Tests\Unit\Support;

use App\Support\Czech;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CzechTest extends TestCase
{
    #[DataProvider('waiting')]
    public function test_waiting_people_are_declined(int $number, string $expected): void
    {
        $this->assertSame($expected, Czech::waiting($number));
    }

    /**
     * @return iterable<array{int, string}>
     */
    public static function waiting(): iterable
    {
        yield [0, 'Nikdo nečeká'];
        yield [1, 'čeká 1 osoba'];
        yield [2, 'čekají 2 osoby'];
        yield [4, 'čekají 4 osoby'];
        yield [5, 'čeká 5 osob'];
        yield [22, 'čeká 22 osob'];
    }

    public function test_cancelled_ticket_sentences(): void
    {
        $this->assertSame('Zruší se 1 čekající lístek.', Czech::cancelledTickets(1));
        $this->assertSame('Zruší se 3 čekající lístky.', Czech::cancelledTickets(3));
        $this->assertSame('Zruší se 11 čekajících lístků.', Czech::cancelledTickets(11));
        $this->assertSame('Nikdo nečeká.', Czech::cancelledTickets(0));
    }
}
