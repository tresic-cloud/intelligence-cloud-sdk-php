<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Testing;

use IntelligenceCloud\Internal\SpecTables;
use IntelligenceCloud\Testing\BodyRules;
use PHPUnit\Framework\TestCase;

/** BodyRules is maintained by hand: it must name the same operations and top-level body fields as SpecTables. */
final class BodyRulesDriftTest extends TestCase
{
    public function testItNamesTheSameOperationsAndBodyFieldsAsTheSpecTables(): void
    {
        $fromSpec = [];
        foreach (SpecTables::OPERATIONS as $id => $op) {
            if (!empty($op['hasBody']) && is_array($op['body'])) {
                $fields = $op['body'];
                sort($fields);
                $fromSpec[$id] = $fields;
            }
        }
        $fromRules = [];
        foreach (BodyRules::OPERATIONS as $id => $rules) {
            $fields = array_keys($rules['fields']);
            sort($fields);
            $fromRules[$id] = $fields;
        }
        ksort($fromSpec);
        ksort($fromRules);
        self::assertSame($fromSpec, $fromRules);
    }

    public function testEveryRequiredFieldIsAKnownField(): void
    {
        foreach (BodyRules::OPERATIONS as $id => $rules) {
            foreach ($rules['required'] as $f) {
                self::assertArrayHasKey($f, $rules['fields'], "$id requires $f");
            }
        }
    }
}
