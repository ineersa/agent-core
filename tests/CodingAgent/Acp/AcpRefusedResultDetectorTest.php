<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\CodingAgent\Acp\AcpRefusedResultDetector;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpRefusedResultDetectorTest extends TestCase
{
    /** What a client that denied a bash call was shown, as the agent wrote it: the hook encodes a refusal as TOON. */
    private const string REFUSAL_AS_TOON = "denied: true\nreason: safeguard_denied\nmessage: \"Tool \"bash\" was denied by SafeGuard: the human denied the operation.\"";

    /** What a hook that set the refusal as an array leaves: it reaches the client as JSON. */
    private const string REFUSAL_AS_JSON = '{"denied":true,"reason":"safeguard_cancelled","message":"Tool \\"bash\\" was cancelled by the user."}';

    #[TestWith([self::REFUSAL_AS_TOON])]
    #[TestWith([self::REFUSAL_AS_JSON])]
    #[TestWith(['{"denied":true,"message":"Tool \\"read\\" was blocked."}'])]
    #[TestWith(["denied: true\nreason: extension_tool_call_hook_failed\nmessage: x\nerror_type: RuntimeException"])]
    public function testTheResultOfARefusedCallSaysSo(string $result): void
    {
        $this->assertTrue(AcpRefusedResultDetector::isRefused($result));
    }

    /** A call that succeeded: its output speaks of a denial, or is a document that carries the field and nothing else. */
    #[TestWith(['{"denied":true}'])]
    #[TestWith(['denied: true'])]
    #[TestWith(['{"denied":true,"category":"destructive","intercepted":true}'])]
    #[TestWith(['{"denied":false,"reason":"safeguard_denied"}'])]
    #[TestWith(['{"denied":"true","reason":"safeguard_denied"}'])]
    #[TestWith(["ls: cannot open '/etc/shadow': Permission denied"])]
    #[TestWith(['The request was denied by the server; retry later.'])]
    #[TestWith([''])]
    public function testAnAnswerThatCarriesTheFieldIsNotARefusal(string $result): void
    {
        $this->assertFalse(AcpRefusedResultDetector::isRefused($result));
    }
}
