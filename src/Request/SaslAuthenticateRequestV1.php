<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Request;

use CrazyGoat\RabbitStream\Buffer\ToArrayInterface;
use CrazyGoat\RabbitStream\Buffer\ToStreamBufferInterface;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Contract\CorrelationInterface;
use CrazyGoat\RabbitStream\Contract\KeyVersionInterface;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Trait\CommandTrait;
use CrazyGoat\RabbitStream\Trait\CorrelationTrait;
use CrazyGoat\RabbitStream\Trait\V1Trait;
use CrazyGoat\RabbitStream\VO\Secret;
use SensitiveParameter;

class SaslAuthenticateRequestV1 implements
    ToStreamBufferInterface,
    ToArrayInterface,
    CorrelationInterface,
    KeyVersionInterface
{
    use CorrelationTrait;
    use V1Trait;
    use CommandTrait;

    /**
     * The password lives in a Secret holder, not in a string property, so that
     * var_export(), serialize(), json_encode() and the (array) cast do not show it.
     */
    private Secret $password;

    public function __construct(
        private string $mechanism,
        private string $username,
        #[SensitiveParameter] string $password,
    ) {
        $this->password = new Secret($password);
    }

    public function toStreamBuffer(): WriteBuffer
    {
        // EXTERNAL and ANONYMOUS carry no credentials: EXTERNAL lets the broker
        // derive the user from the TLS client certificate, ANONYMOUS logs in as
        // the broker anonymous user, so both send an empty SASL response (#1153, #1163).
        $response = in_array($this->mechanism, ['EXTERNAL', 'ANONYMOUS'], true)
            ? ''
            : "\0" . $this->username . "\0" . $this->password->reveal();

        return self::getKeyVersion($this->getCorrelationId())
            ->addString($this->mechanism)
            ->addBytes($response);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'mechanism' => $this->mechanism,
            'username' => $this->username,
            'password' => '***',
        ];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    public static function getKey(): int
    {
        return KeyEnum::SASL_AUTHENTICATE->value;
    }
}
