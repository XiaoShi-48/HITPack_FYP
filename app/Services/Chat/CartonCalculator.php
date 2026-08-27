<?php

namespace App\Services\Chat;

class CartonCalculator
{
    // Rounds up to the nearest whole carton — never under-orders.
    public function calculate(int $pax, int $pcsPerCarton): int
    {
        return (int) ceil($pax / $pcsPerCarton);
    }
}