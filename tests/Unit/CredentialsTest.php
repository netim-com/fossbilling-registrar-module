<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/library/Registrar/Adapter/Netim.php';

test('Netim requires only the selected account and protects both passwords', function (): void {
    $form = Registrar_Adapter_Netim::getConfig()['form'];
    foreach (['' => false, 'Sandbox' => true] as $prefix => $testMode) {
        foreach (['Username', 'Password'] as $key) {
            expect($form[$prefix . $key][1]['required_when'])->toBe(['test_mode' => $testMode]);
        }
        expect($form[$prefix . 'Password'][0])->toBe('password')
            ->and($form[$prefix . 'Password'][1]['secret'])->toBeTrue();
    }
});

test('Netim selects credentials after FOSSBilling sets the mode', function (): void {
    $live = ['Username' => 'live-id', 'Password' => 'live-secret'];
    $sandbox = ['SandboxUsername' => 'test-id', 'SandboxPassword' => 'test-secret'];
    $credentials = new ReflectionMethod(Registrar_Adapter_Netim::class, 'credentials');
    $adapter = new Registrar_Adapter_Netim($live + $sandbox);
    expect($credentials->invoke($adapter))->toBe(array_values($live));
    $adapter->enableTestMode();
    expect($credentials->invoke($adapter))->toBe(array_values($sandbox))
        ->and($credentials->invoke((new Registrar_Adapter_Netim($sandbox))->enableTestMode()))->toBe(array_values($sandbox));
});

test('Netim rejects incomplete accounts before connecting', function (): void {
    $adapter = new Registrar_Adapter_Netim([
        'Username' => 'live-id', 'SandboxPassword' => 'test-secret',
    ]);
    expect(fn () => $adapter->getTldPricing())->toThrow(Registrar_Exception::class, 'Netim live');
    $adapter->enableTestMode();
    expect(fn () => $adapter->getTldPricing())->toThrow(Registrar_Exception::class, 'Netim sandbox');
});
