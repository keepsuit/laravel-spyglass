<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * @internal
 */
final class SafeMessage
{
    /**
     * The driver message and the bindings of a query error can hold personal data: only the SQL is kept.
     */
    public static function of(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return 'SQLSTATE['.self::sqlState($e).']'.self::driverCode($e).": {$e->getSql()}";
        }

        if ($e instanceof PDOException) {
            return 'SQLSTATE['.self::sqlState($e).']'.self::driverCode($e);
        }

        $message = $e->getMessage();

        // Wrappers such as `ViewException` copy the message of the database error they wrap.
        for ($previous = $e->getPrevious(), $depth = 0; $previous !== null && $depth < 50; $previous = $previous->getPrevious(), $depth++) {
            if (($previous instanceof QueryException || $previous instanceof PDOException) && $previous->getMessage() !== '') {
                $message = str_replace($previous->getMessage(), self::of($previous), $message);
            }
        }

        return $message;
    }

    /**
     * The code of a connection error is the driver's (e.g. MySQL 2002), not the SQLSTATE.
     */
    private static function sqlState(QueryException|PDOException $e): string
    {
        if (is_string($e->errorInfo[0] ?? null)) {
            return $e->errorInfo[0];
        }

        return preg_match('/^SQLSTATE\[(\w+)]/', $e->getMessage(), $match) ? $match[1] : (string) $e->getCode();
    }

    /**
     * The driver's error code (e.g. MySQL 1146) tells apart errors that share a SQLSTATE such as HY000.
     */
    private static function driverCode(QueryException|PDOException $e): string
    {
        $code = $e->errorInfo[1] ?? null;

        return is_int($code) || (is_string($code) && $code !== '') ? " {$code}" : '';
    }
}
