<?php

declare(strict_types=1);

/*
 * This file is part of the StixxOpenApiCommandBundle package.
 *
 * (c) Stixx
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Stixx\OpenApiCommandBundle\Tests\Unit\Controller\ArgumentResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stixx\OpenApiCommandBundle\Attribute\CommandObject;
use Stixx\OpenApiCommandBundle\Controller\ArgumentResolver\CommandValueResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

final class CommandValueResolverTest extends TestCase
{
    private MockObject&DenormalizerInterface $serializer;
    private CommandValueResolver $resolver;

    protected function setUp(): void
    {
        $this->serializer = $this->createMock(DenormalizerInterface::class);
        $this->resolver = new CommandValueResolver($this->serializer);
    }

    public function testResolveReturnsEmptyWhenNoAttribute(): void
    {
        // Arrange
        $request = new Request();
        $argument = new ArgumentMetadata('command', stdClass::class, false, false, null);

        // Act
        $result = $this->resolver->resolve($request, $argument);

        // Assert
        $this->assertSame([], iterator_to_array($result));
    }

    public function testResolveReturnsEmptyWhenTypeCannotBeResolved(): void
    {
        // Arrange
        $request = new Request();
        $attribute = new CommandObject(class: null);
        $argument = new ArgumentMetadata('command', null, false, false, null, false, [$attribute]);

        // Act
        $result = $this->resolver->resolve($request, $argument);

        // Assert
        $this->assertSame([], iterator_to_array($result));
    }

    /**
     * @param array<string, mixed> $expectedPayload
     */
    #[DataProvider('provideResolveRequests')]
    public function testResolveRequests(Request $request, ArgumentMetadata $argument, array $expectedPayload, string $expectedType): void
    {
        // Arrange
        $expectedObject = new stdClass();

        $this->serializer->expects($this->once())
            ->method('denormalize')
            ->with($expectedPayload, $expectedType)
            ->willReturn($expectedObject);

        // Act
        $result = $this->resolver->resolve($request, $argument);
        $actual = iterator_to_array($result);

        // Assert
        $this->assertCount(1, $actual);
        $this->assertSame($expectedObject, $actual[0]);
    }

    /**
     * @return iterable<string, array{Request, ArgumentMetadata, array<string, mixed>, string}>
     */
    public static function provideResolveRequests(): iterable
    {
        yield 'with attribute class' => [
            new Request(),
            new ArgumentMetadata('command', null, false, false, null, false, [new CommandObject(class: stdClass::class)]),
            [],
            stdClass::class,
        ];

        yield 'with argument type' => [
            new Request(),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            [],
            stdClass::class,
        ];

        yield 'with route class' => [
            new Request(attributes: ['_command_class' => stdClass::class]),
            new ArgumentMetadata('command', 'object', false, false, null, false, [new CommandObject()]),
            [],
            stdClass::class,
        ];

        yield 'with request body only' => [
            self::createJsonRequest('{"foo":"bar"}'),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            ['foo' => 'bar'],
            stdClass::class,
        ];

        yield 'with parameters only' => [
            new Request(
                query: ['queryParam' => 'queryValue'],
                attributes: ['routeParam' => 'routeValue', '_internal' => 'ignore']
            ),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            ['routeParam' => 'routeValue', 'queryParam' => 'queryValue'],
            stdClass::class,
        ];

        yield 'ignores parameters with integer keys' => [
            new Request(
                query: ['queryParam' => 'queryValue', 0 => 'positional'],
                attributes: ['routeParam' => 'routeValue', 1 => 'positional']
            ),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            ['routeParam' => 'routeValue', 'queryParam' => 'queryValue'],
            stdClass::class,
        ];

        yield 'with precedence' => [
            self::createJsonRequest(
                '{"key":"bodyValue", "other":"bodyOther", "unique":"bodyUnique"}',
                ['key' => 'queryValue'],
                ['key' => 'routeValue', 'other' => 'routeOther']
            ),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            [
                'key' => 'routeValue',
                'other' => 'routeOther',
                'unique' => 'bodyUnique',
            ],
            stdClass::class,
        ];

        yield 'merges payload route and query' => [
            self::createJsonRequest(
                '{"body":"value", "override":"body"}',
                ['query' => 'value', 'override' => 'query'],
                ['route' => 'value', 'override' => 'route', '_not_included' => 'secret']
            ),
            new ArgumentMetadata('command', stdClass::class, false, false, null, false, [new CommandObject()]),
            [
                'body' => 'value',
                'override' => 'route',
                'route' => 'value',
                'query' => 'value',
            ],
            stdClass::class,
        ];
    }

    #[DataProvider('provideValidationFailures')]
    public function testResolveValidationFailures(Request $request, string $expectedMessage): void
    {
        // Arrange
        $attribute = new CommandObject(class: stdClass::class);
        $argument = new ArgumentMetadata('command', null, false, false, null, false, [$attribute]);

        // Assert
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage($expectedMessage);

        // Act
        iterator_to_array($this->resolver->resolve($request, $argument));
    }

    /**
     * @return iterable<string, array{Request, string}>
     */
    public static function provideValidationFailures(): iterable
    {
        yield 'unsupported content type' => [
            new Request(server: ['HTTP_CONTENT_TYPE' => 'text/plain'], content: '{"foo":"bar"}'),
            'Unsupported Content-Type. Expecting application/json',
        ];

        yield 'invalid JSON' => [
            self::createJsonRequest('{invalid}'),
            'Invalid JSON body',
        ];
    }

    public function testResolveThrowsOnDenormalizationFailure(): void
    {
        // Arrange
        $request = new Request();
        $attribute = new CommandObject(class: stdClass::class);
        $argument = new ArgumentMetadata('command', null, false, false, null, false, [$attribute]);

        $this->serializer->expects($this->once())
            ->method('denormalize')
            ->willThrowException(new NotEncodableValueException('Fail'));

        // Assert
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Unable to map request to command: Fail');

        // Act
        iterator_to_array($this->resolver->resolve($request, $argument));
    }

    /**
     * @param array<string, mixed> $expectedPayload
     */
    #[DataProvider('provideQueryParameterCoercionCases')]
    public function testResolveCoercesQueryScalarsAgainstConstructorTypes(Request $request, array $expectedPayload): void
    {
        // Arrange — the resolver must coerce string query params (`"1"`, `"true"`, `"1.5"`)
        // to the declared scalar constructor parameter types before handing off to the
        // denormalizer. Without coercion, Symfony's ObjectNormalizer rejects strings for
        // typed scalar properties, producing a 400 on every paginated list endpoint.
        $argument = new ArgumentMetadata(
            'command',
            CommandValueResolverTestPaginatedCommand::class,
            false,
            false,
            null,
            false,
            [new CommandObject()]
        );

        $this->serializer->expects($this->once())
            ->method('denormalize')
            ->with($expectedPayload, CommandValueResolverTestPaginatedCommand::class)
            ->willReturn(new stdClass());

        // Act
        iterator_to_array($this->resolver->resolve($request, $argument));

        // Assert — expectation verified by mock `with()` matcher.
    }

    /**
     * @return iterable<string, array{Request, array<string, mixed>}>
     */
    public static function provideQueryParameterCoercionCases(): iterable
    {
        yield 'string "1" coerces to int 1 for typed int parameter' => [
            new Request(query: ['page' => '1']),
            ['page' => 1],
        ];

        yield 'string "1.5" coerces to float 1.5 for typed float parameter' => [
            new Request(query: ['ratio' => '1.5']),
            ['ratio' => 1.5],
        ];

        yield 'string "true" coerces to bool true for typed bool parameter' => [
            new Request(query: ['archived' => 'true']),
            ['archived' => true],
        ];

        yield 'string "false" coerces to bool false for typed bool parameter' => [
            new Request(query: ['archived' => 'false']),
            ['archived' => false],
        ];

        yield 'invalid int string stays as string so validator surfaces its error' => [
            new Request(query: ['page' => 'not-a-number']),
            ['page' => 'not-a-number'],
        ];

        yield 'string "1" stays as string for typed string parameter' => [
            new Request(query: ['status' => '1']),
            ['status' => '1'],
        ];

        yield 'union-typed parameter is skipped (int|string stays string)' => [
            new Request(query: ['limit' => '25']),
            ['limit' => '25'],
        ];

        yield 'missing constructor parameter key is left alone' => [
            new Request(query: ['unknownParameter' => '1']),
            ['unknownParameter' => '1'],
        ];

        yield 'route attribute string coerces to int the same as a query string' => [
            new Request(attributes: ['page' => '7']),
            ['page' => 7],
        ];

        yield 'zero coerces to int 0 (verifies the strict !== null guard rather than a truthy check)' => [
            new Request(query: ['page' => '0']),
            ['page' => 0],
        ];

        yield 'zero-point-zero coerces to float 0.0 (verifies the strict !== null guard)' => [
            new Request(query: ['ratio' => '0.0']),
            ['ratio' => 0.0],
        ];

        yield 'negative integer string coerces to a negative int' => [
            new Request(query: ['page' => '-1']),
            ['page' => -1],
        ];

        yield 'zero from a route attribute coerces to int 0 the same as from a query string' => [
            new Request(attributes: ['page' => '0']),
            ['page' => 0],
        ];

        yield 'negative integer from a route attribute coerces to a negative int' => [
            new Request(attributes: ['page' => '-3']),
            ['page' => -3],
        ];
    }

    public function testResolveSkipsCoercionWhenTargetClassHasNoConstructor(): void
    {
        // Arrange
        $request = new Request(query: ['page' => '1']);
        $argument = new ArgumentMetadata(
            'command',
            stdClass::class,
            false,
            false,
            null,
            false,
            [new CommandObject()]
        );

        $this->serializer->expects($this->once())
            ->method('denormalize')
            ->with(['page' => '1'], stdClass::class)
            ->willReturn(new stdClass());

        // Act
        iterator_to_array($this->resolver->resolve($request, $argument));

        // Assert — expectation verified by mock.
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $attributes
     */
    private static function createJsonRequest(string $content, array $query = [], array $attributes = []): Request
    {
        $request = new Request($query, [], $attributes, [], [], [], $content);
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }
}

/**
 * Test-only command class exercising every parameter type variation the coercion
 * logic needs to recognise. Kept in the same file to avoid scattering test fixtures.
 *
 * @internal
 */
final readonly class CommandValueResolverTestPaginatedCommand
{
    public function __construct(
        public int $page = 1,
        public float $ratio = 0.0,
        public bool $archived = false,
        public string $status = '',
        public int|string $limit = 20,
    ) {
    }
}
