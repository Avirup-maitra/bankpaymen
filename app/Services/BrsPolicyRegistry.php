<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Pluggable bank-specific Auto-BRS policy registry.
 * Allows onboarding additional banks (HDFC, Axis, BoB, PNB, Canara) by registering
 * an AutoBrsRuleEngine subclass instead of hardcoding bank conditionals.
 */
class BrsPolicyRegistry
{
    /** @var array<string, class-string<AutoBrsRuleEngine>> */
    private array $policies = [
        'ICICI' => IciciReconciliationRules::class,
        'SBI' => SbiReconciliationRules::class,
    ];

    /**
     * @param  class-string<AutoBrsRuleEngine>  $policyClass
     */
    public function register(string $bankType, string $policyClass): void
    {
        $key = strtoupper(trim($bankType));
        if ($key === '' || ! is_subclass_of($policyClass, AutoBrsRuleEngine::class)) {
            throw new InvalidArgumentException("Policy for '{$bankType}' must extend ".AutoBrsRuleEngine::class.'.');
        }

        $this->policies[$key] = $policyClass;
    }

    public function supports(string $bankType): bool
    {
        return isset($this->policies[strtoupper(trim($bankType))]);
    }

    /**
     * @return list<string>
     */
    public function supportedBanks(): array
    {
        return array_keys($this->policies);
    }

    public function resolve(string $bankType): AutoBrsRuleEngine
    {
        $key = strtoupper(trim($bankType));
        $class = $this->policies[$key] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException("No Auto-BRS policy registered for bank '{$bankType}'. Supported: ".implode(', ', $this->supportedBanks()).'.');
        }

        return app($class);
    }
}
