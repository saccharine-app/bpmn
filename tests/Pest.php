<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
// use Tests\TestCase;
use Saccharine\Bpmn\Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(Saccharine\Bpmn\Tests\TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');