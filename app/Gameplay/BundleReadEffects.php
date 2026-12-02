<?php

namespace App\Gameplay;

use App\Models\Agent;

final class BundleReadEffects
{
    private ?int $tokenVersion = null;

    private ?string $credentialHash = null;

    public bool $evictResetCache = false;

    public function record(?int $tokenVersion, #[\SensitiveParameter] ?string $credential, bool $unauthorized): void
    {
        $this->evictResetCache = true;
        if ($unauthorized && $tokenVersion !== null && $credential !== null) {
            $this->tokenVersion = $tokenVersion;
            $this->credentialHash = hash('sha256', $credential);
        }
    }

    public function applyCredentialEffect(Agent $agent): void
    {
        if ($this->credentialHash !== null && $this->tokenVersion === $agent->token_version
            && hash_equals($this->credentialHash, hash('sha256', $agent->credential()))) {
            $agent->update(['connection_state' => 'invalid_credential']);
        }
    }
}
