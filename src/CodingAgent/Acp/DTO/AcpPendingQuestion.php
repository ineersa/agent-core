<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;

/**
 * A human input a session waits for, as the request the ACP client answers.
 *
 * A tool approval is asked as a permission request whose option ids are the exact option strings of
 * the question; an ask_human question is asked as a form with a single "answer" property. A question
 * no ACP request can carry keeps its id, to be answered with the cancellation, and has no request.
 */
final readonly class AcpPendingQuestion
{
    public function __construct(
        public string $questionId,
        public RequestPermissionRequest|Form|null $request,
    ) {
    }
}
