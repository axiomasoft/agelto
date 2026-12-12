<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

test('диагностика, телеметрия и команды здоровья не выполняют Schema::hasTable для обязательных таблиц', function (): void {
    $allowed = [
        'Repositories/Admin/AdministratorRepository.php',
        'Repositories/Procurement/Process/Diagnostics/PipelineAlertRepository.php',
    ];

    $violations = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        $relative = $file->getRelativePathname();
        if (in_array($relative, $allowed, strict: true)) {
            continue;
        }
        if (str_contains($file->getContents(), 'Schema::hasTable(')) {
            $violations[] = $relative;
        }
    }

    expect($violations)->toBe([]);
});
