<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Parity;

use PHPUnit\Framework\TestCase;

/**
 * The repository copy of the waiter model must stay byte-identical with the
 * digest contract of the shared evidence, and the recorded checker report
 * must describe the reproducible run.
 *
 * Revision 1.3.0 models live requests. Earlier baselines remain frozen.
 */
final class WaiterModelDistributionTest extends TestCase
{
    private const DIRECTORY = __DIR__.'/../../tools/waiter-model';

    public function test_model_files_match_the_shared_digest_contract(): void
    {
        self::assertSame('070d03165011b0fe1ac24d36890910c62613505639a8af66bc4ad91f5c7ffb5d', hash_file('sha256', self::DIRECTORY.'/waiter_model_check.py'));
        self::assertSame('3ef96e4391ac8c27d528ad4c611a141032a6e0d917c97c24512a358fb1be8168', hash_file('sha256', self::DIRECTORY.'/waiter-model.v2.json'));
        self::assertSame('1f727e470040dec8e81a400f3f346e37ab450d4b7856e11c5013c79bad1247ab', hash_file('sha256', self::DIRECTORY.'/checker-report.v2.json'));
        self::assertSame('13b10c1e095d38c55c787328bb1a3eaf55384ca2a654bdcb5bec51ed2b55b017', hash_file('sha256', self::DIRECTORY.'/waiter-model.json'));
        self::assertSame('30a6ff404d3d2e31a9f35478d980e1bc7ad15e140cb442ffc0d425a71a8902cf', hash_file('sha256', self::DIRECTORY.'/checker-report.json'));
    }

    public function test_live_waiter_model_matches_the_shared_checker_and_frozen_corpus(): void
    {
        $model = json_decode((string) file_get_contents(self::DIRECTORY.'/waiter-model.v3.json'), true, 512, JSON_THROW_ON_ERROR);
        $report = json_decode((string) file_get_contents(self::DIRECTORY.'/checker-report.v3.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('c13c710a58efd64b2a281b1c27c70abf5f25429193341c166461b1eb4c4cccb0', hash_file('sha256', self::DIRECTORY.'/checker-report.v3.json'));
        self::assertSame('8133d72c7fd3620dca6a010eee52a514a2fbefad4ee10a9d61067d596a410b58', $report['checker_sha256']);
        self::assertSame('20def64d01fa96113695c3ea83fbbb6eb1b7ac7a4d2e31db09bb525f59c93c1a', $report['model_sha256']);
        self::assertSame($report['checker_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter_model_check_v3.py'));
        self::assertSame($report['model_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter-model.v3.json'));
        self::assertSame($model['corpus']['sha256'], hash_file('sha256', __DIR__.'/../fixtures/parity/sdk-parity-accepted.json'));
        self::assertSame('1.3.0', $model['model_version']);
        self::assertSame($model['model_version'], $report['model_version']);
        self::assertSame('envai-waiter-model-checker/1.3.0', $report['checker_version']);
        self::assertSame('942e61b745914617d2c146ace2a4b311850729f7', $model['server_pin']);
        self::assertSame('tools/waiter-model/', $model['distribution']['targets']['php']);
        self::assertTrue($report['ok']);
        self::assertFalse($report['canonical']['truncated']);
        self::assertSame(992, $report['canonical']['explored']);
        self::assertSame(1048, $report['canonical']['edges']);
        self::assertSame(10, $report['canonical']['max_depth']);
        self::assertCount(24, $report['canonical']['witnesses']);
        self::assertCount(18, $report['mutants']);
        self::assertCount(20, $model['invariants']);
        self::assertSame([], $report['uncovered_invariants']);
    }

    public function test_php_stop_order_extends_the_pinned_live_model(): void
    {
        $model = json_decode((string) file_get_contents(self::DIRECTORY.'/waiter-model.php.v1.json'), true, 512, JSON_THROW_ON_ERROR);
        $report = json_decode((string) file_get_contents(self::DIRECTORY.'/checker-report.php.v1.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('5c0350162c09a4b38b03661f7adb29aa398d287788fe8f95a52bdbbd7a9d905a', hash_file('sha256', self::DIRECTORY.'/checker-report.php.v1.json'));
        self::assertSame($model['base_checker_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter_model_check_v3.py'));
        self::assertSame($model['base_model_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter-model.v3.json'));
        self::assertSame($report['checker_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter_model_check_php_v1.py'));
        self::assertSame($report['model_sha256'], hash_file('sha256', self::DIRECTORY.'/waiter-model.php.v1.json'));
        self::assertSame('php-stop-order/1.0.0', $report['version']);
        self::assertTrue($report['ok']);
        self::assertSame([], $report['canonical']['failures']);
        self::assertCount(12, $report['canonical']['witnesses']);
        self::assertCount(5, $report['mutants']);
    }

    public function test_model_and_report_describe_the_pinned_server_and_the_reproducible_run(): void
    {
        $model = json_decode((string) file_get_contents(self::DIRECTORY.'/waiter-model.v2.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('envai-teams-waiter-lifecycle', $model['model_id']);
        self::assertSame('1.2.0', $model['model_version']);
        self::assertSame('942e61b745914617d2c146ace2a4b311850729f7', $model['server_pin']);
        self::assertSame('independent_jobs', $model['required_features']['independent']);
        self::assertSame('delegated_job_lifecycle', $model['required_features']['delegated']);
        self::assertSame('tools/waiter-model/', $model['distribution']['targets']['php']);
        self::assertCount(10, $model['invariants']);
        self::assertCount(11, $model['mutants']);

        // The late terminal snapshot is evidence for the deadline invariants.
        foreach (['P1', 'P6', 'P8'] as $id) {
            $invariant = array_values(array_filter($model['invariants'], static fn (array $entry): bool => $entry['id'] === $id));
            self::assertCount(1, $invariant, $id);
            self::assertContains('independent.timeout.terminal_after_deadline', $invariant[0]['evidence_case_ids'], $id);
        }

        $report = json_decode((string) file_get_contents(self::DIRECTORY.'/checker-report.v2.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('envai-waiter-model-checker/1.1.0', $report['checker_version']);
        self::assertSame('1.2.0', $report['model_version']);
        self::assertSame('3ef96e4391ac8c27d528ad4c611a141032a6e0d917c97c24512a358fb1be8168', $report['model_sha256']);
        self::assertTrue($report['canonical_ok']);
        self::assertTrue($report['all_mutants_caught']);
        self::assertSame(192, $report['canonical']['explored']);
        self::assertSame(184, $report['canonical']['edges']);
        self::assertFalse($report['canonical']['truncated']);
        self::assertCount(11, $report['mutants']);
    }
}
