<?php

declare(strict_types=1);

/* The one function of the framework that Cache::flexible needs. */

if (!function_exists('app')) {
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    function app(string $class): object
    {
        return Illuminate\Container\Container::getInstance()->make($class);
    }
}
