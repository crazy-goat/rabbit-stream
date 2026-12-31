<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\AmqpDecoder;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AmqpDecoderMessageTest extends TestCase
{
    /**
     * Helper to build a described type section.
     *
     * @param int<0, 255> $descriptor AMQP smallulong descriptor
     */
    private function buildSection(int $descriptor, string $valueData): string
    {
        // 0x00 + smallulong descriptor + value
        return "\x00\x53" . chr($descriptor) . $valueData;
    }

    /**
     * Helper to build a Data section (0x75) with binary content.
     */
    private function buildDataSection(string $content): string
    {
        // Data section uses vbin32 for the content
        $length = strlen($content);
        $valueData = "\xb0" . pack('N', $length) . $content;
        return $this->buildSection(0x75, $valueData);
    }

    /**
     * Helper to build a Properties section (0x73) from a list.
     *
     * @param array<string, string|int> $properties
     */
    private function buildPropertiesSection(array $properties): string
    {
        // Build list8 with properties
        $listItems = '';
        $count = 0;

        // Properties list has up to 13 fields in order
        $fieldOrder = [
            'message-id',
            'user-id',
            'to',
            'subject',
            'reply-to',
            'correlation-id',
            'content-type',
            'content-encoding',
            'absolute-expiry-time',
            'creation-time',
            'group-id',
            'group-sequence',
            'reply-to-group-id',
        ];

        // Find the last field index that has a value
        $lastIndex = -1;
        foreach ($fieldOrder as $index => $fieldName) {
            if (isset($properties[$fieldName])) {
                $lastIndex = $index;
            }
        }

        // Build list up to the last field with a value
        for ($i = 0; $i <= $lastIndex; $i++) {
            $fieldName = $fieldOrder[$i];
            if (isset($properties[$fieldName])) {
                $fieldValue = $properties[$fieldName];
                if (is_string($fieldValue)) {
                    // Use str8-utf8 for strings
                    $listItems .= "\xa1" . chr(strlen($fieldValue) & 0xFF) . $fieldValue;
                } elseif (is_int($fieldValue)) {
                    if ($fieldValue >= 0 && $fieldValue <= 255) {
                        // Use smalluint for small positive integers
                        $listItems .= "\x52" . chr($fieldValue);
                    } else {
                        // Use uint32 for larger integers
                        $listItems .= "\x70" . pack('N', $fieldValue);
                    }
                }
            } else {
                // Fill with null for missing fields
                $listItems .= "\x40"; // null
            }
            $count++;
        }

        // Build list8: size (1 byte) + count (1 byte) + items
        $listSize = strlen($listItems) + 1; // +1 for count byte
        $listData = "\xc0" . chr($listSize & 0xFF) . chr($count & 0xFF) . $listItems;

        return $this->buildSection(0x73, $listData);
    }

    /**
     * Helper to build an ApplicationProperties section (0x74) from a map.
     *
     * @param array<string, string|int|bool|null> $properties
     */
    private function buildApplicationPropertiesSection(array $properties): string
    {
        // Build map8 with properties
        $mapItems = '';
        $count = 0;

        foreach ($properties as $key => $value) {
            // Key: str8-utf8
            $mapItems .= "\xa1" . chr(strlen((string) $key) & 0xFF) . $key;

            // Value
            if (is_string($value)) {
                $mapItems .= "\xa1" . chr(strlen($value) & 0xFF) . $value;
            } elseif (is_int($value)) {
                if ($value >= 0 && $value <= 255) {
                    $mapItems .= "\x52" . chr($value);
                } else {
                    $mapItems .= "\x70" . pack('N', $value);
                }
            } elseif (is_bool($value)) {
                $mapItems .= $value ? "\x41" : "\x42";
            } elseif (is_null($value)) {
                $mapItems .= "\x40";
            }
            $count++;
        }

        // Build map8: size (1 byte) + count (1 byte) + items
        // count is number of pairs * 2 (key + value)
        $mapSize = strlen($mapItems) + 1; // +1 for count byte
        $mapData = "\xc1" . chr($mapSize & 0xFF) . chr(($count * 2) & 0xFF) . $mapItems;

        return $this->buildSection(0x74, $mapData);
    }

    /**
     * Helper to build a MessageAnnotations section (0x72) from a map.
     *
     * @param array<string, string|int> $annotations
     */
    private function buildMessageAnnotationsSection(array $annotations): string
    {
        // Similar to ApplicationProperties
        $mapItems = '';
        $count = 0;

        foreach ($annotations as $key => $value) {
            // Key: str8-utf8 or sym8
            $mapItems .= "\xa3" . chr(strlen((string) $key) & 0xFF) . $key;

            // Value
            if (is_string($value)) {
                $mapItems .= "\xa1" . chr(strlen($value) & 0xFF) . $value;
            } elseif (is_int($value)) {
                if ($value >= 0 && $value <= 255) {
                    $mapItems .= "\x52" . chr($value);
                } else {
                    $mapItems .= "\x70" . pack('N', $value);
                }
            }
            $count++;
        }

        $mapSize = strlen($mapItems) + 1;
        $mapData = "\xc1" . chr($mapSize & 0xFF) . chr(($count * 2) & 0xFF) . $mapItems;

        return $this->buildSection(0x72, $mapData);
    }

    /**
     * Helper to build an AmqpValue section (0x77).
     */
    private function buildAmqpValueSection(string|int $value): string
    {
        $valueData = is_string($value)
            ? "\xa1" . chr(strlen($value) & 0xFF) . $value
            : "\x52" . chr($value & 0xFF);
        return $this->buildSection(0x77, $valueData);
    }

    // ========== Test cases ==========

    public function testDecodeSimpleMessageWithDataOnly(): void
    {
        // Simple message: just a Data section
        $message = $this->buildDataSection('Hello World');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Hello World', $sections['body']);
        $this->assertSame([], $sections['properties']);
        $this->assertSame([], $sections['applicationProperties']);
        $this->assertNull($sections['header']);
    }

    public function testDecodeMessageWithProperties(): void
    {
        // Message with Properties + Data
        $properties = [
            'message-id' => 'msg-123',
            'content-type' => 'application/json',
        ];

        $message = $this->buildPropertiesSection($properties) .
                   $this->buildDataSection('{"key":"value"}');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('{"key":"value"}', $sections['body']);
        $properties = is_array($sections['properties']) ? $sections['properties'] : [];
        $this->assertSame('msg-123', $properties['message-id']);
        $this->assertSame('application/json', $properties['content-type']);
    }

    public function testDecodeMessageWithApplicationProperties(): void
    {
        // Message with ApplicationProperties + Data
        $appProps = [
            'x-custom-header' => 'custom-value',
            'priority' => 5,
        ];

        $message = $this->buildApplicationPropertiesSection($appProps) .
                   $this->buildDataSection('Body content');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Body content', $sections['body']);
        $appProps = is_array($sections['applicationProperties']) ? $sections['applicationProperties'] : [];
        $this->assertSame('custom-value', $appProps['x-custom-header']);
        $this->assertSame(5, $appProps['priority']);
    }

    public function testDecodeFullMessage(): void
    {
        // Full message: Properties + ApplicationProperties + Data
        $properties = [
            'message-id' => 'msg-456',
            'subject' => 'Test Subject',
            'content-type' => 'text/plain',
        ];

        $appProps = [
            'source' => 'test-suite',
            'version' => 1,
        ];

        $message = $this->buildPropertiesSection($properties) .
                   $this->buildApplicationPropertiesSection($appProps) .
                   $this->buildDataSection('Full message body');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Full message body', $sections['body']);
        $properties = is_array($sections['properties']) ? $sections['properties'] : [];
        $this->assertSame('msg-456', $properties['message-id']);
        $this->assertSame('Test Subject', $properties['subject']);
        $this->assertSame('text/plain', $properties['content-type']);
        $appProps = is_array($sections['applicationProperties']) ? $sections['applicationProperties'] : [];
        $this->assertSame('test-suite', $appProps['source']);
        $this->assertSame(1, $appProps['version']);
    }

    public function testDecodeDocumentedCompleteMessageExample(): void
    {
        // Byte-for-byte fixture from docs/en/advanced/amqp-message-decoding.md.
        $message = "\x00\x53\x70\xc0\x02\x01\x42"
            . "\x00\x53\x73\xc0\x24\x08"
            . "\xa1\x09message-1"
            . "\x40\x40\x40\x40\x40"
            . "\xa1\x0atext/plain"
            . "\xa1\x05utf-8"
            . "\x00\x53\x74\xc1\x1e\x04"
            . "\xa1\x07country\xa1\x02US"
            . "\xa1\x04city\xa1\x08New York"
            . "\x00\x53\x75\xa0\x0dHello, World!";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([false], $sections['header']);
        $this->assertSame([
            'message-id' => 'message-1',
            'content-type' => 'text/plain',
            'content-encoding' => 'utf-8',
        ], $sections['properties']);
        $this->assertSame([
            'country' => 'US',
            'city' => 'New York',
        ], $sections['applicationProperties']);
        $this->assertSame('Hello, World!', $sections['body']);
    }

    public function testDecodeMessageWithAmqpValueBody(): void
    {
        // Message with AmqpValue instead of Data
        $message = $this->buildAmqpValueSection('String value');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('String value', $sections['body']);
    }

    public function testDecodeMessageWithAmqpValueInt(): void
    {
        // Message with AmqpValue containing an integer
        $message = $this->buildAmqpValueSection(42);

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame(42, $sections['body']);
    }

    public function testDecodeMessageWithDataThenAmqpValueBody(): void
    {
        $message = $this->buildDataSection('abc') . $this->buildAmqpValueSection(42);

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame(42, $sections['body']);
    }

    public function testDecodeMessageWithAmqpValueThenDataBody(): void
    {
        $message = $this->buildAmqpValueSection(42) . $this->buildDataSection('abc');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('abc', $sections['body']);
    }

    public function testDecodeMessageWithMessageAnnotations(): void
    {
        // Message with MessageAnnotations + Data
        $annotations = [
            'x-opt-sequence-number' => 12345,
        ];

        $message = $this->buildMessageAnnotationsSection($annotations) .
                   $this->buildDataSection('Annotated message');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Annotated message', $sections['body']);
        $annotations = is_array($sections['messageAnnotations']) ? $sections['messageAnnotations'] : [];
        $this->assertSame(12345, $annotations['x-opt-sequence-number']);
    }

    public function testDecodeMessagePreservesIntegerKeysInApplicationPropertiesAndAnnotations(): void
    {
        // AMQP map8 with a smalluint key (1) and a string value ("x").
        $map = "\xc1\x06\x02\x52\x01\xa1\x01x";
        $message = $this->buildSection(0x74, $map) . $this->buildSection(0x72, $map);

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([1 => 'x'], $sections['applicationProperties']);
        $this->assertSame([1 => 'x'], $sections['messageAnnotations']);
    }

    public function testDecodeMessageWithMultipleDataSections(): void
    {
        // Message with multiple Data sections (should be concatenated)
        $message = $this->buildDataSection('Part 1') .
                   $this->buildDataSection('Part 2') .
                   $this->buildDataSection('Part 3');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Part 1Part 2Part 3', $sections['body']);
    }

    public function testDecodeMessageWithManyDataSections(): void
    {
        $sectionCount = 50000;
        $parts = array_fill(0, $sectionCount, $this->buildDataSection('x'));
        $sections = AmqpDecoder::decodeMessage(implode('', $parts));

        $this->assertSame(str_repeat('x', $sectionCount), $sections['body']);
    }

    public function testDecodeMessageWithAllProperties(): void
    {
        // Test all 13 properties fields
        $properties = [
            'message-id' => 'msg-id',
            'user-id' => 'user123',
            'to' => 'destination',
            'subject' => 'test-subject',
            'reply-to' => 'reply-dest',
            'correlation-id' => 'corr-123',
            'content-type' => 'application/json',
            'content-encoding' => 'gzip',
            'absolute-expiry-time' => 1234567890,
            'creation-time' => 1234567000,
            'group-id' => 'group-1',
            'group-sequence' => 1,
            'reply-to-group-id' => 'reply-group',
        ];

        $message = $this->buildPropertiesSection($properties) .
                   $this->buildDataSection('Test');

        $sections = AmqpDecoder::decodeMessage($message);

        $properties = is_array($sections['properties']) ? $sections['properties'] : [];
        $this->assertSame('msg-id', $properties['message-id']);
        $this->assertSame('user123', $properties['user-id']);
        $this->assertSame('destination', $properties['to']);
        $this->assertSame('test-subject', $properties['subject']);
        $this->assertSame('reply-dest', $properties['reply-to']);
        $this->assertSame('corr-123', $properties['correlation-id']);
        $this->assertSame('application/json', $properties['content-type']);
        $this->assertSame('gzip', $properties['content-encoding']);
        $this->assertSame(1234567890, $properties['absolute-expiry-time']);
        $this->assertSame(1234567000, $properties['creation-time']);
        $this->assertSame('group-1', $properties['group-id']);
        $this->assertSame(1, $properties['group-sequence']);
        $this->assertSame('reply-group', $properties['reply-to-group-id']);
    }

    public function testDecodeMessageRejectsPropertiesListWithMoreThanThirteenFields(): void
    {
        $listItems = str_repeat("\x40", 14);
        $listData = "\xc0" . chr(strlen($listItems) + 1) . chr(14) . $listItems;
        $message = $this->buildSection(0x73, $listData);

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Properties section (0x73) contains 14 fields; maximum is 13');

        AmqpDecoder::decodeMessage($message);
    }

    public function testDecodeEmptyMessage(): void
    {
        // Empty message (no sections)
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Empty message data');
        AmqpDecoder::decodeMessage('');
    }

    public function testDecodeMessageWithoutDescribedTypeMarker(): void
    {
        // Message that doesn't start with 0x00
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected described type marker (0x00)');

        AmqpDecoder::decodeMessage("\x01\x02\x03");
    }

    public function testDecodeMessageWithUnknownSection(): void
    {
        // Message with an unknown section (should be skipped)
        $unknownSection = "\x00\x53\x99\x52\x01"; // Unknown descriptor 0x99
        $message = $unknownSection . $this->buildDataSection('Body');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Body', $sections['body']);
    }

    public function testDecodeMessageWithHeaderSection(): void
    {
        // Message with Header section
        // Header is a list with: durable, priority, ttl, first-acquirer, delivery-count
        $headerList = "\xc0\x01\x00"; // Empty list (size=1, count=0)
        $headerSection = "\x00\x53\x70" . $headerList;

        $message = $headerSection . $this->buildDataSection('With header');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('With header', $sections['body']);
        $this->assertSame([], $sections['header']);
    }

    public function testDecodeMessageWithFooterSection(): void
    {
        // Message with Footer section
        $footerMap = "\xc1\x01\x00"; // Empty map (size=1, count=0)
        $footerSection = "\x00\x53\x78" . $footerMap;

        $message = $this->buildDataSection('With footer') . $footerSection;

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('With footer', $sections['body']);
        $this->assertSame([], $sections['footer']);
    }

    public function testDecodeMessageWithHeaderList0(): void
    {
        // Header section using list0 (0x45) — empty list without size/count bytes
        $headerSection = "\x00\x53\x70\x45"; // described(0x70, list0)

        $message = $headerSection . $this->buildDataSection('With list0 header');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('With list0 header', $sections['body']);
        $this->assertSame([], $sections['header']);
    }

    /**
     * Helper to build a described section with a symbolic descriptor (0xa3 sym8).
     */
    private function buildSymbolicSection(string $name, string $valueData): string
    {
        return "\x00\xa3" . pack('C', strlen($name)) . $name . $valueData;
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function sectionSymbolProvider(): array
    {
        return [
            'header' => ['amqp:header:list', 0x70],
            'delivery-annotations' => ['amqp:delivery-annotations:map', 0x71],
            'message-annotations' => ['amqp:message-annotations:map', 0x72],
            'properties' => ['amqp:properties:list', 0x73],
            'application-properties' => ['amqp:application-properties:map', 0x74],
            'data' => ['amqp:data:binary', 0x75],
            'amqp-sequence' => ['amqp:amqp-sequence:list', 0x76],
            'amqp-value' => ['amqp:amqp-value:*', 0x77],
            'footer' => ['amqp:footer:map', 0x78],
        ];
    }

    public function testDecodeDataSectionWithSymbolicDescriptorKeepsBody(): void
    {
        // Repro from #925: a Data section with the symbolic descriptor amqp:data:binary
        $message = $this->buildSymbolicSection('amqp:data:binary', "\xb0\x00\x00\x00\x05hello");

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('hello', $sections['body']);
    }

    /**
     * @dataProvider sectionSymbolProvider
     */
    public function testSymbolicSectionDescriptorDecodesLikeNumericCode(string $name, int $code): void
    {
        // Same value bytes for both forms; only the descriptor differs.
        // Properties (0x73) must be a list (#944), so it gets a non-empty list8 instead of binary.
        $valueData = $code === 0x73 ? "\xc0\x04\x01\xa1\x01x" : "\xa0\x02hi";
        $numeric = "\x00\x53" . pack('C', $code) . $valueData;
        $symbolic = $this->buildSymbolicSection($name, $valueData);

        $this->assertSame(
            AmqpDecoder::decodeMessage($numeric),
            AmqpDecoder::decodeMessage($symbolic)
        );
    }

    public function testSymbolicHeaderDescriptorSetsHeader(): void
    {
        $message = $this->buildSymbolicSection('amqp:header:list', "\x45");

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([], $sections['header']);
    }

    public function testSymbolicPropertiesDescriptorSetsMessageId(): void
    {
        // A list8 with one field, so a skipped section can't pass as an empty one (#1013).
        $message = "\x00\xa3\x14amqp:properties:list\xc0\x04\x01\xa1\x01x";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertIsArray($sections['properties']);
        $this->assertSame('x', $sections['properties']['message-id'] ?? null);
    }

    public function testUnknownSymbolicDescriptorIsSkipped(): void
    {
        $message = $this->buildSymbolicSection('amqp:unknown:list', "\x52\x01")
            . $this->buildDataSection('Body');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Body', $sections['body']);
    }

    /**
     * Descriptors that equal 0x70 under loose PHP comparison, but are not the Header descriptor.
     *
     * @return array<string, array{string}>
     */
    public static function looseHeaderDescriptorProvider(): array
    {
        return [
            'boolean true' => ["\x41"],
            'string "112"' => ["\xa1\x03112"],
            'double 112.0' => ["\x82" . pack('E', 112.0)],
        ];
    }

    /**
     * @dataProvider looseHeaderDescriptorProvider
     */
    public function testLooseDescriptorDoesNotReplaceHeader(string $descriptor): void
    {
        // A real Header (list0) first, then a fake section with a loose descriptor and ubyte 7
        $realHeader = "\x00\x53\x70\x45";
        $fakeSection = "\x00" . $descriptor . "\x50\x07";

        $sections = AmqpDecoder::decodeMessage($realHeader . $fakeSection);

        $this->assertSame([], $sections['header']);
    }

    /**
     * @dataProvider looseHeaderDescriptorProvider
     */
    public function testLooseDescriptorWithoutHeaderLeavesHeaderNull(string $descriptor): void
    {
        $sections = AmqpDecoder::decodeMessage("\x00" . $descriptor . "\x45");

        $this->assertNull($sections['header']);
    }

    public function testLooseDescriptorDoesNotSetBody(): void
    {
        // The value is binary, so only a real Data section could set the body
        $message = "\x00\xa1\x03112" . "\xa0\x02hi";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('', $sections['body']);
    }

    // ========== Malformed Properties section (issue #944, cases 3 and 4) ==========

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonListPropertiesProvider(): iterable
    {
        // Before #944 each of these gave empty properties (or, for the map,
        // shifted keys into the list index) with no error.
        yield 'smalluint (case 3)' => ["\x00\x53\x73\x52\x07"];
        yield 'map with int key 0 (case 4)' => ["\x00\x53\x73\xc1\x06\x02\x52\x00\xa1\x01x"];
        yield 'empty map8' => ["\x00\x53\x73\xc1\x01\x00"];
    }

    /**
     * @dataProvider nonListPropertiesProvider
     */
    public function testPropertiesSectionThatIsNotAListThrows(string $message): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Properties section (0x73) must be a list');

        AmqpDecoder::decodeMessage($message);
    }

    public function testNullPropertiesSectionDecodesToNoFieldsTolerantly(): void
    {
        // Tolerated (#944): a null Properties value gives [], as it did before the fix.
        $sections = AmqpDecoder::decodeMessage("\x00\x53\x73\x40" . $this->buildDataSection('body'));

        $this->assertSame([], $sections['properties']);
        $this->assertSame('body', $sections['body']);
    }

    public function testPropertiesSectionAsMapNamesTheFormatCode(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('got format code 0xc1');

        AmqpDecoder::decodeMessage("\x00\x53\x73\xc1\x06\x02\x52\x00\xa1\x01x");
    }

    public function testEmptyListPropertiesSectionDecodesToNoFields(): void
    {
        $sections = AmqpDecoder::decodeMessage("\x00\x53\x73\x45" . $this->buildDataSection('body'));

        $this->assertSame([], $sections['properties']);
        $this->assertSame('body', $sections['body']);
    }

    public function testList8PropertiesSectionDecodes(): void
    {
        // list8: size 4 (count byte + 3 content bytes), count 1, message-id "x"
        $sections = AmqpDecoder::decodeMessage("\x00\x53\x73\xc0\x04\x01\xa1\x01x");

        $this->assertSame(['message-id' => 'x'], $sections['properties']);
    }

    public function testList32PropertiesSectionDecodes(): void
    {
        // list32: size 7 (4 count bytes + 3 content bytes), count 1, message-id "x"
        $sections = AmqpDecoder::decodeMessage("\x00\x53\x73\xd0\x00\x00\x00\x07\x00\x00\x00\x01\xa1\x01x");

        $this->assertSame(['message-id' => 'x'], $sections['properties']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonBinaryDataProvider(): iterable
    {
        yield 'char' => ["\x73\x00\x00\x00A"];
        yield 'sym8' => ["\xa3\x01A"];
        yield 'sym32' => ["\xb3\x00\x00\x00\x01A"];
        yield 'str8' => ["\xa1\x01A"];
        yield 'str32' => ["\xb1\x00\x00\x00\x01A"];
    }

    /**
     * @dataProvider nonBinaryDataProvider
     */
    public function testDataSectionWithNonBinaryValueThrows(string $value): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Data section (0x75) must carry binary data');

        AmqpDecoder::decodeMessage("\x00\x53\x75" . $value);
    }

    // ========== Tolerated body mixes (issue #944, case 2) ==========

    public function testAmqpValueThenDataJoinsStringBodiesTolerantly(): void
    {
        // Case 2: AMQP 1.0 allows one body kind per message. The string bytes are joined.
        $message = $this->buildAmqpValueSection('X') . $this->buildDataSection('Y');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('XY', $sections['body']);
    }

    public function testDataThenAmqpValueKeepsOnlyTheAmqpValueTolerantly(): void
    {
        // Case 2, other order: the AmqpValue replaces the Data body.
        $message = $this->buildDataSection('Y') . $this->buildAmqpValueSection('X');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('X', $sections['body']);
    }

    // ========== Valid section kinds still decode (issue #944) ==========

    public function testEveryValidSectionKindDecodes(): void
    {
        $message = "\x00\x53\x70\xc0\x02\x01\x42"                 // Header 0x70: list8, durable false
            . "\x00\x53\x71\xc1\x06\x02\xa1\x01k\x52\x01"         // DeliveryAnnotations 0x71: map8 {k: 1}
            . "\x00\x53\x72\xc1\x06\x02\xa1\x01m\x52\x02"         // MessageAnnotations 0x72: map8 {m: 2}
            . "\x00\x53\x73\xc0\x04\x01\xa1\x01x"                 // Properties 0x73: list8, message-id "x"
            . "\x00\x53\x74\xc1\x06\x02\xa1\x01a\x52\x03"         // ApplicationProperties 0x74: map8 {a: 3}
            . "\x00\x53\x75\xa0\x04body"                          // Data 0x75: vbin8 "body"
            . "\x00\x53\x78\xc1\x06\x02\xa1\x01f\x52\x04";        // Footer 0x78: map8 {f: 4}

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([false], $sections['header']);
        $this->assertSame(['k' => 1], $sections['deliveryAnnotations']);
        $this->assertSame(['m' => 2], $sections['messageAnnotations']);
        $this->assertSame(['message-id' => 'x'], $sections['properties']);
        $this->assertSame(['a' => 3], $sections['applicationProperties']);
        $this->assertSame('body', $sections['body']);
        $this->assertSame(['f' => 4], $sections['footer']);
    }

    public function testAmqpSequenceThenDataGivesTheDataBodyTolerantly(): void
    {
        // Case 2: the AmqpSequence body is discarded with no error; the Data body is kept.
        $message = "\x00\x53\x76\xc0\x03\x01\x52\x2a" . $this->buildDataSection('Y');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Y', $sections['body']);
    }

    public function testTwoAmqpSequenceSectionsConcatenateInOrder(): void
    {
        // GitHub #1052: AMQP 1.0 allows several AmqpSequence sections; the body
        // is the concatenation of their elements, not only the last section.
        $message = "\x00\x53\x76\xc0\x03\x01\x52\x2a"
            . "\x00\x53\x76\xc0\x03\x01\x52\x2b";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([42, 43], $sections['body']);
    }

    public function testThreeAmqpSequenceSectionsConcatenateInOrder(): void
    {
        $message = "\x00\x53\x76\xc0\x03\x01\x52\x2a"
            . "\x00\x53\x76\xc0\x03\x01\x52\x2b"
            . "\x00\x53\x76\xc0\x03\x01\x52\x2c";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([42, 43, 44], $sections['body']);
    }

    public function testAmqpSequenceAfterDataDoesNotResurrectAnEarlierSequence(): void
    {
        // Sequence, then Data (tolerated replacement), then Sequence again: only
        // the last sequence is the body - the discarded first one must not return.
        $message = "\x00\x53\x76\xc0\x03\x01\x52\x2a"
            . $this->buildDataSection('Y')
            . "\x00\x53\x76\xc0\x03\x01\x52\x2b";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([43], $sections['body']);
    }

    public function testDataThenAmqpSequenceKeepsOnlyTheSequenceTolerantly(): void
    {
        $message = $this->buildDataSection('Y')
            . "\x00\x53\x76\xc0\x03\x01\x52\x2a";

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame([42], $sections['body']);
    }

    public function testTwoAmqpValueSectionsKeepTheLastOneTolerantly(): void
    {
        $message = $this->buildAmqpValueSection('X')
            . $this->buildAmqpValueSection('Z');

        $sections = AmqpDecoder::decodeMessage($message);

        $this->assertSame('Z', $sections['body']);
    }
    public function testAmqpSequenceBodyDecodes(): void
    {
        // AmqpSequence 0x76: list8 with one smalluint 42
        $sections = AmqpDecoder::decodeMessage("\x00\x53\x76\xc0\x03\x01\x52\x2a");

        $this->assertSame([42], $sections['body']);
    }
}
