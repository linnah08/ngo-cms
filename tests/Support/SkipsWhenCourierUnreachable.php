<?php

/**
 * For the courier tests that talk to the real Speedy / BoxNow / Econt APIs: when the
 * courier can't be reached (timeout, DNS, connection refused), the test is
 * skipped, not failed. A slow courier server is not a bug in our code, and
 * one such timeout used to turn a whole full run red at random.
 *
 * Only transport errors ("… cURL error: …") are skipped. An answer from the
 * courier that our code mishandles still fails the test.
 */
trait SkipsWhenCourierUnreachable
{
    protected function invokeTestMethod(string $methodName, array $testArguments): mixed
    {
        try {
            return parent::invokeTestMethod($methodName, $testArguments);
        } catch (RuntimeException $e) {
            if (preg_match('/^(Speedy|BoxNow|Econt)( auth)? cURL error: /', $e->getMessage())) {
                $this->markTestSkipped('Courier unreachable: ' . $e->getMessage());
            }
            throw $e;
        }
    }
}
