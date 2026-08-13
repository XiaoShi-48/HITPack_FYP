<?php

namespace App\Services\Chat;

class CartonCalculator
{
    public function calculate(int $pax, int $pcsPerCarton): int
    {
        return (int) ceil($pax / $pcsPerCarton);
    }
}