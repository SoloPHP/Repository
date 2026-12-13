<?php

declare(strict_types=1);

namespace Solo\Repository\Tests\Core;

use BackedEnum;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Repository\Internal\FieldValue;
use Solo\Repository\Tests\Core\Fixtures\EnumValueCodeType;
use Solo\Repository\Tests\Core\Fixtures\EnumValueLevel;
use Solo\Repository\Tests\Core\Fixtures\EnumValueNumeral;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderPriority;
use Solo\Repository\Tests\Core\Fixtures\ModelOrderStatus;
use Solo\Repository\Tests\Core\Fixtures\ModelVatRate;
use Solo\Repository\Visibility;
use Stringable;
use UnitEnum;

final class FieldValueAcceptTest extends TestCase
{
    private const string INTEGER = 'an integer or a canonical decimal string';
    private const string DECIMAL = 'a finite number or a decimal string';
    private const string FLOAT = 'a finite number or a numeric string';
    private const string BOOLEAN = 'a boolean, 0 or 1';
    private const string STRING = 'a string, an integer or a Stringable';
    private const string ENUM = 'a string or a Stringable';
    private const string SIMPLE_ARRAY = 'an array';

    #[DataProvider('backedCasesInTheFormOfTheType')]
    public function testABackedCaseOfATypeWithARuleIsItsBackingValue(
        string $type,
        BackedEnum $case,
        int|string $expected,
    ): void {
        self::assertSame($expected, FieldValue::accept('field', $type, $case));
    }

    /** @return iterable<string, array{string, BackedEnum, int|string}> */
    public static function backedCasesInTheFormOfTheType(): iterable
    {
        yield 'smallint, int-backed' => [Types::SMALLINT, EnumValueLevel::Two, 2];
        yield 'integer, int-backed' => [Types::INTEGER, ModelOrderPriority::High, 2];
        yield 'integer, int-backed zero' => [Types::INTEGER, EnumValueLevel::Zero, 0];
        yield 'bigint, int-backed' => [Types::BIGINT, ModelOrderPriority::Low, 1];
        // The backing value is not cast: a canonical integer string is the form the column binds.
        yield 'smallint, string-backed canonical integer' => [Types::SMALLINT, ModelVatRate::Reduced, '7'];
        yield 'integer, string-backed canonical integer' => [Types::INTEGER, ModelVatRate::Standard, '20'];
        yield 'bigint, string-backed canonical integer' => [Types::BIGINT, EnumValueNumeral::One, '1'];
        yield 'bigint, string-backed beyond the PHP integer range' => [
            Types::BIGINT,
            EnumValueNumeral::Beyond,
            '9223372036854775808',
        ];
        yield 'decimal, int-backed' => [Types::DECIMAL, EnumValueLevel::Two, 2];
        yield 'decimal, string-backed decimal' => [Types::DECIMAL, EnumValueNumeral::Half, '0.50'];
        yield 'decimal, string-backed with leading zeros' => [Types::DECIMAL, EnumValueNumeral::Padded, '007'];
        yield 'decimal, string-backed beyond the PHP integer range' => [
            Types::DECIMAL,
            EnumValueNumeral::Beyond,
            '9223372036854775808',
        ];
        yield 'float, int-backed' => [Types::FLOAT, EnumValueLevel::One, 1];
        yield 'float, string-backed exponent' => [Types::FLOAT, EnumValueNumeral::Exponent, '1e3'];
        yield 'smallfloat, int-backed' => [Types::SMALLFLOAT, EnumValueLevel::Two, 2];
        yield 'smallfloat, string-backed decimal' => [Types::SMALLFLOAT, EnumValueNumeral::Half, '0.50'];
        yield 'boolean, int-backed zero' => [Types::BOOLEAN, EnumValueLevel::Zero, 0];
        yield 'boolean, int-backed one' => [Types::BOOLEAN, EnumValueLevel::One, 1];
        yield 'boolean, string-backed one' => [Types::BOOLEAN, EnumValueNumeral::One, '1'];
        yield 'string, string-backed' => [Types::STRING, ModelOrderStatus::Paid, 'paid'];
        yield 'string, int-backed' => [Types::STRING, ModelOrderPriority::High, 2];
        yield 'ascii string, string-backed' => [Types::ASCII_STRING, ModelOrderStatus::New, 'new'];
        yield 'ascii string, int-backed' => [Types::ASCII_STRING, EnumValueLevel::Zero, 0];
        yield 'text, string-backed' => [Types::TEXT, EnumValueNumeral::Word, 'many'];
        yield 'text, int-backed' => [Types::TEXT, EnumValueLevel::One, 1];
        yield 'guid, string-backed' => [Types::GUID, ModelOrderStatus::Paid, 'paid'];
        yield 'guid, int-backed' => [Types::GUID, EnumValueLevel::Two, 2];
        yield 'enum, string-backed' => [Types::ENUM, ModelOrderStatus::Paid, 'paid'];
        yield 'enum, string-backed number' => [Types::ENUM, ModelVatRate::Standard, '20'];
    }

    #[DataProvider('backedCasesOutsideTheFormOfTheType')]
    public function testABackedCaseWhoseBackingValueBreaksTheRuleIsRejected(
        string $type,
        BackedEnum $case,
        string $expected,
    ): void {
        try {
            FieldValue::accept('field', $type, $case);
            self::fail('Expected the backing value to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);
            self::assertSame('Field "field" requires ' . $expected . '.', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string, BackedEnum, string}> */
    public static function backedCasesOutsideTheFormOfTheType(): iterable
    {
        yield 'smallint, word' => [Types::SMALLINT, ModelOrderStatus::New, self::INTEGER];
        yield 'integer, word' => [Types::INTEGER, ModelOrderStatus::Paid, self::INTEGER];
        yield 'integer, leading zeros' => [Types::INTEGER, EnumValueNumeral::Padded, self::INTEGER];
        yield 'integer, decimal' => [Types::INTEGER, EnumValueNumeral::Half, self::INTEGER];
        yield 'integer, exponent' => [Types::INTEGER, EnumValueNumeral::Exponent, self::INTEGER];
        yield 'integer, beyond the PHP integer range' => [Types::INTEGER, EnumValueNumeral::Beyond, self::INTEGER];
        yield 'smallint, beyond the PHP integer range' => [Types::SMALLINT, EnumValueNumeral::Beyond, self::INTEGER];
        yield 'bigint, word' => [Types::BIGINT, EnumValueNumeral::Word, self::INTEGER];
        yield 'bigint, leading zeros' => [Types::BIGINT, EnumValueNumeral::Padded, self::INTEGER];
        yield 'decimal, word' => [Types::DECIMAL, ModelOrderStatus::Paid, self::DECIMAL];
        yield 'decimal, exponent' => [Types::DECIMAL, EnumValueNumeral::Exponent, self::DECIMAL];
        yield 'float, word' => [Types::FLOAT, EnumValueNumeral::Word, self::FLOAT];
        yield 'float, overflow' => [Types::FLOAT, EnumValueNumeral::Overflow, self::FLOAT];
        yield 'smallfloat, word' => [Types::SMALLFLOAT, ModelOrderStatus::New, self::FLOAT];
        yield 'smallfloat, overflow' => [Types::SMALLFLOAT, EnumValueNumeral::Overflow, self::FLOAT];
        yield 'boolean, int-backed two' => [Types::BOOLEAN, EnumValueLevel::Two, self::BOOLEAN];
        yield 'boolean, word' => [Types::BOOLEAN, ModelOrderStatus::Paid, self::BOOLEAN];
        yield 'boolean, string-backed number' => [Types::BOOLEAN, ModelVatRate::Standard, self::BOOLEAN];
        // MySQL would read the integer as a member index.
        yield 'enum, int-backed' => [Types::ENUM, ModelOrderPriority::High, self::ENUM];
        // No backing value is an array, so no case has the form of a simple array.
        yield 'simple array, string-backed' => [Types::SIMPLE_ARRAY, ModelOrderStatus::Paid, self::SIMPLE_ARRAY];
        yield 'simple array, int-backed' => [Types::SIMPLE_ARRAY, EnumValueLevel::One, self::SIMPLE_ARRAY];
    }

    public function testTheRejectionOfACaseNamesTheField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "priority" requires an integer or a canonical decimal string.');

        FieldValue::accept('priority', Types::INTEGER, ModelOrderStatus::Paid);
    }

    #[DataProvider('enumsAndTypesWithoutARule')]
    public function testATypeWithoutARuleKeepsTheSameEnumInstance(string $type, UnitEnum $case): void
    {
        self::assertSame($case, FieldValue::accept('field', $type, $case));
    }

    /** @return iterable<string, array{string, UnitEnum}> */
    public static function enumsAndTypesWithoutARule(): iterable
    {
        $types = [
            'json' => Types::JSON,
            'immutable datetime' => Types::DATETIME_IMMUTABLE,
            'mutable datetime' => Types::DATETIME_MUTABLE,
            'date' => Types::DATE_IMMUTABLE,
            'time' => Types::TIME_IMMUTABLE,
            'date interval' => Types::DATEINTERVAL,
            'binary' => Types::BINARY,
            'blob' => Types::BLOB,
            'bcmath number' => Types::NUMBER,
            'custom type' => EnumValueCodeType::NAME,
            'name of no registered type' => 'repo_enum_value_unregistered',
        ];
        $cases = [
            'string-backed case' => ModelOrderStatus::Paid,
            'int-backed case' => ModelOrderPriority::High,
            'pure case' => Visibility::All,
        ];
        foreach ($types as $typeLabel => $type) {
            foreach ($cases as $caseLabel => $case) {
                yield $typeLabel . ', ' . $caseLabel => [$type, $case];
            }
        }
    }

    #[DataProvider('typesWithARule')]
    public function testAPureEnumIsRejectedByEveryTypeWithARule(string $type, string $expected): void
    {
        try {
            FieldValue::accept('field', $type, Visibility::All);
            self::fail('Expected the pure enum to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(InvalidArgumentException::class, $exception::class);
            self::assertSame('Field "field" requires ' . $expected . '.', $exception->getMessage());
        }
    }

    /**
     * NULL has the form of no type with a rule, so accept() rejects it as it rejects any other
     * value outside the form: whether a column or a condition takes NULL is the caller's to decide
     * before it asks, as Repository and PredicateCompiler do.
     */
    #[DataProvider('typesWithARule')]
    public function testNullIsRejectedByEveryTypeWithARuleSoCallersDecideOnItFirst(
        string $type,
        string $expected,
    ): void {
        try {
            FieldValue::accept('field', $type, null);
            self::fail('Expected NULL to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Field "field" requires ' . $expected . '.', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function typesWithARule(): iterable
    {
        yield 'smallint' => [Types::SMALLINT, self::INTEGER];
        yield 'integer' => [Types::INTEGER, self::INTEGER];
        yield 'bigint' => [Types::BIGINT, self::INTEGER];
        yield 'decimal' => [Types::DECIMAL, self::DECIMAL];
        yield 'float' => [Types::FLOAT, self::FLOAT];
        yield 'smallfloat' => [Types::SMALLFLOAT, self::FLOAT];
        yield 'boolean' => [Types::BOOLEAN, self::BOOLEAN];
        yield 'string' => [Types::STRING, self::STRING];
        yield 'ascii string' => [Types::ASCII_STRING, self::STRING];
        yield 'text' => [Types::TEXT, self::STRING];
        yield 'guid' => [Types::GUID, self::STRING];
        yield 'enum' => [Types::ENUM, self::ENUM];
        yield 'simple array' => [Types::SIMPLE_ARRAY, self::SIMPLE_ARRAY];
    }

    #[DataProvider('typesWithoutARule')]
    public function testNullPassesThroughATypeWithoutARule(string $type): void
    {
        self::assertNull(FieldValue::accept('field', $type, null));
    }

    /** @return iterable<string, array{string}> */
    public static function typesWithoutARule(): iterable
    {
        yield 'json' => [Types::JSON];
        yield 'immutable datetime' => [Types::DATETIME_IMMUTABLE];
        yield 'binary' => [Types::BINARY];
        yield 'custom type' => [EnumValueCodeType::NAME];
    }

    #[DataProvider('valuesInTheFormOfTheType')]
    public function testAValueThatIsNoEnumIsReturnedAsItIs(string $type, mixed $value): void
    {
        self::assertSame($value, FieldValue::accept('field', $type, $value));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function valuesInTheFormOfTheType(): iterable
    {
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'paid';
            }
        };

        yield 'integer' => [Types::INTEGER, 5];
        // Not cast to the integer it names.
        yield 'canonical integer string' => [Types::INTEGER, '-12'];
        yield 'bigint beyond the PHP integer range' => [Types::BIGINT, '9223372036854775808'];
        yield 'decimal string with its zeros' => [Types::DECIMAL, '-0012.50'];
        yield 'decimal float' => [Types::DECIMAL, 2.5];
        yield 'float exponent string' => [Types::FLOAT, '1e3'];
        yield 'smallfloat' => [Types::SMALLFLOAT, 0.5];
        yield 'boolean' => [Types::BOOLEAN, true];
        yield 'boolean string' => [Types::BOOLEAN, '0'];
        yield 'string' => [Types::STRING, 'paid'];
        yield 'integer for a string' => [Types::STRING, 2];
        yield 'the same Stringable for a text' => [Types::TEXT, $stringable];
        yield 'the same Stringable for an enum' => [Types::ENUM, $stringable];
        yield 'simple array' => [Types::SIMPLE_ARRAY, ['a', 'b']];
        // Elements are not looked into: DBAL joins them, and a case among them is its to refuse.
        yield 'simple array holding a case' => [Types::SIMPLE_ARRAY, ['a', ModelOrderStatus::Paid]];
        yield 'json array' => [Types::JSON, ['status' => ModelOrderStatus::Paid]];
        yield 'json false' => [Types::JSON, false];
        yield 'the same date' => [Types::DATETIME_IMMUTABLE, new DateTimeImmutable('2026-01-02 03:04:05')];
        yield 'a date string DBAL will refuse' => [Types::DATETIME_IMMUTABLE, '2026-01-01'];
        yield 'binary string' => [Types::BINARY, "\x00\xff"];
        yield 'custom type value' => [EnumValueCodeType::NAME, 1.5];
    }

    #[DataProvider('valuesOutsideTheFormOfTheType')]
    public function testAValueThatIsNoEnumIsValidatedAsAssertDoes(string $type, mixed $value, string $expected): void
    {
        try {
            FieldValue::assert('field', $type, $value);
            self::fail('Expected assert() to reject the value.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Field "field" requires ' . $expected . '.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "field" requires ' . $expected . '.');
        FieldValue::accept('field', $type, $value);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function valuesOutsideTheFormOfTheType(): iterable
    {
        yield 'integer float' => [Types::INTEGER, 1.0, self::INTEGER];
        yield 'integer with a suffix' => [Types::INTEGER, '1abc', self::INTEGER];
        yield 'integer with leading zeros' => [Types::BIGINT, '007', self::INTEGER];
        yield 'integer boolean' => [Types::SMALLINT, true, self::INTEGER];
        yield 'decimal exponent' => [Types::DECIMAL, '1e3', self::DECIMAL];
        yield 'decimal infinity' => [Types::DECIMAL, INF, self::DECIMAL];
        yield 'float letters' => [Types::FLOAT, 'abc', self::FLOAT];
        yield 'smallfloat not a number' => [Types::SMALLFLOAT, NAN, self::FLOAT];
        yield 'boolean word' => [Types::BOOLEAN, 'false', self::BOOLEAN];
        yield 'boolean two' => [Types::BOOLEAN, 2, self::BOOLEAN];
        yield 'string boolean' => [Types::GUID, true, self::STRING];
        yield 'string float' => [Types::STRING, 1.5, self::STRING];
        yield 'text array' => [Types::TEXT, ['a'], self::STRING];
        yield 'enum member index' => [Types::ENUM, 1, self::ENUM];
        yield 'enum false' => [Types::ENUM, false, self::ENUM];
        yield 'simple array string' => [Types::SIMPLE_ARRAY, 'a,b', self::SIMPLE_ARRAY];
    }

    public function testAssertItselfStillRejectsABackedCase(): void
    {
        // assert() checks a value as it is bound: only accept() knows a case by its backing value.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "status" requires a string, an integer or a Stringable.');

        FieldValue::assert('status', Types::STRING, ModelOrderStatus::Paid);
    }
}
