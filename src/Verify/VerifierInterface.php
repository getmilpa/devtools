<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Verify;

/** A convention verifier: reflects a live, autoloaded class and reports how it deviates. */
interface VerifierInterface
{
    /**
     * Check a generated class name. An unresolvable name is a finding of the verifier.
     */
    public function verify(string $fqcn): VerificationResult;
}
