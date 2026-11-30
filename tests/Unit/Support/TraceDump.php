<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Support;

use Psr\Http\Message\RequestInterface;

/** Everything an exception chain shows: messages, trace text, and every frame's arguments in full. */
trait TraceDump
{
    private static function everything(\Throwable $e): string
    {
        $out = '';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $out .= $x::class . $x->getMessage() . (string) $x . $x->getTraceAsString();
            foreach ($x->getTrace() as $frame) {
                $out .= self::renderArg($frame['args'] ?? []);
            }
            try {
                $out .= serialize($x);
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    private static function renderArg(mixed $v): string
    {
        if (is_array($v)) {
            return '[' . implode(', ', array_map(fn ($k, $x) => $k . '=>' . self::renderArg($x), array_keys($v), $v)) . ']';
        }
        if ($v instanceof RequestInterface) {
            return \GuzzleHttp\Psr7\Message::toString($v);
        }
        if ($v instanceof \JsonSerializable || $v instanceof \Stringable) {
            return print_r($v, true) . var_export($v, true);
        }
        return is_object($v) ? get_class($v) : var_export($v, true);
    }
}
