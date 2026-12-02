<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class McpOAuthConfigDTO
{
    /** @param list<string> $scopes */
    public function __construct(
        #[SerializedName('clientId')]
        public ?string $clientId = null,
        #[SerializedName('clientSecret')]
        public ?string $clientSecret = null,
        #[Assert\When(expression: 'this.clientId !== null', constraints: [new Assert\NotBlank(message: 'A configured OAuth client requires an issuer.')])]
        public ?string $issuer = null,
        #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
        public array $scopes = [],
        #[SerializedName('redirectUri')]
        public ?string $redirectUri = null,
    ) {
    }
}
