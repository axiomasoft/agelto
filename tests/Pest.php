<?php

declare(strict_types=1);

use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Providers\GeminiWireCodec;
use Tests\Support\RefreshTestDatabase;
use Tests\Support\RoutesToTokenDatabase;
use Tests\Support\TestIdentity;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshTestDatabase::class)
    ->in('Feature');

// Only explicitly reviewed in-memory tests use Pest's plain PHPUnit base.
// Keep the application and its fixture registrations for every new Unit file.
$standalone = [
    __DIR__.'/Unit/Admin/AdminRouteInventoryContractTest.php',
    __DIR__.'/Unit/Architecture/CoreKnowsNoDocumentTypeTest.php',
    __DIR__.'/Unit/Architecture/DirectorySizeGuardTest.php',
    __DIR__.'/Unit/Architecture/DomainLayoutTest.php',
    __DIR__.'/Unit/Architecture/FinancialPrecisionTest.php',
    __DIR__.'/Unit/Architecture/HistoryModulePlatformAgnosticTest.php',
    __DIR__.'/Unit/Architecture/JobRetryContractGuardTest.php',
    __DIR__.'/Unit/Architecture/PlatformContractSupportTest.php',
    __DIR__.'/Unit/Architecture/PlatformExtensionContractTest.php',
    __DIR__.'/Unit/Architecture/PlatformUiBoundaryTest.php',
    __DIR__.'/Unit/Architecture/PlatformsBaselineOriginTest.php',
    __DIR__.'/Unit/Architecture/PlatformsDomainLayoutTest.php',
    __DIR__.'/Unit/Architecture/ProcessCoreArchTest.php',
    __DIR__.'/Unit/Architecture/ProcessOperatorBoundaryTest.php',
    __DIR__.'/Unit/Architecture/SourceTargetIndexTest.php',
    __DIR__.'/Unit/Config/EnvExampleContractTest.php',
    __DIR__.'/Unit/Docs/DocsIntegrityTest.php',
    __DIR__.'/Unit/Health/PlatformCheckVerdictTest.php',
    __DIR__.'/Unit/Llm/Accounting/CostMathAndPricingSnapshotTest.php',
    __DIR__.'/Unit/Llm/Accounting/OpenAiReceiptPolicyTest.php',
    __DIR__.'/Unit/Llm/Accounting/ProviderReceiptPoliciesV2Test.php',
    __DIR__.'/Unit/Llm/Accounting/ReportMoneyAndTrackingUsageTest.php',
    __DIR__.'/Unit/Llm/AgentHub/AgentHubReceiptPolicyTest.php',
    __DIR__.'/Unit/Llm/Assets/AgentHubDocumentReadTest.php',
    __DIR__.'/Unit/Llm/Assets/OpenAiFileAndCostsClientTest.php',
    __DIR__.'/Unit/Llm/Prompts/ContractAttributeReaderTest.php',
    __DIR__.'/Unit/Llm/Prompts/DocumentTypeScopeTest.php',
    __DIR__.'/Unit/Llm/Prompts/JsonSchemaGeneratorTest.php',
    __DIR__.'/Unit/Llm/Prompts/SchemaUtilities2026Test.php',
    __DIR__.'/Unit/Llm/ProviderFailureFactsTest.php',
    __DIR__.'/Unit/Llm/Routing/GeminiV1AndInteractionsClientTest.php',
    __DIR__.'/Unit/Llm/Routing/OpenAiChatCompletionsClientTest.php',
    __DIR__.'/Unit/Llm/Routing/OpenAiResponsesClientTest.php',
    __DIR__.'/Unit/Ops/RulesTest.php',
    __DIR__.'/Unit/Organization/OrganizationIdentifierDataTest.php',
    __DIR__.'/Unit/Platforms/Eis/Csv/EisCsvParserTest.php',
    __DIR__.'/Unit/Platforms/Eis/EisProcedureTypeTest.php',
    __DIR__.'/Unit/Platforms/Eis/Listing/EisCrawlerProxySeederTest.php',
    __DIR__.'/Unit/Procurement/Acquisition/Listing/ListingCursorPersistenceTest.php',
    __DIR__.'/Unit/Procurement/BrowseHub/DesktopTaskErrorTest.php',
    __DIR__.'/Unit/Procurement/Discovery/NoveltySamplerTest.php',
    __DIR__.'/Unit/Procurement/Document/Archive/ArchiveEntryValidatorUnitTest.php',
    __DIR__.'/Unit/Procurement/Document/Download/DocumentExtensionDetectorTest.php',
    __DIR__.'/Unit/Procurement/Document/EstimateComparisonGroupTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/Arps110ParserTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/Column10SwapInspectorTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/ContractRegionTermsTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/DocxStructureTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/GgeXmlParserAndDetectorTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/IsolatedPhpRunnerAndSheetHeadersTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/SpreadsheetCoverageRegressionTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/SpreadsheetSheetHeaderReaderTest.php',
    __DIR__.'/Unit/Procurement/Document/Prepare/XlsxCellIndexTest.php',
    __DIR__.'/Unit/Procurement/Document/Storage/BlobRetentionPolicyTest.php',
    __DIR__.'/Unit/Procurement/Document/Storage/RepresentationEstimateSignalsTest.php',
    __DIR__.'/Unit/Procurement/Evaluation/EvalGateEvaluatorTest.php',
    __DIR__.'/Unit/Procurement/Extraction/AssembledRepairTest.php',
    __DIR__.'/Unit/Procurement/Extraction/DirectBatchReceiptMapperTest.php',
    __DIR__.'/Unit/Procurement/Extraction/GeminiContinuationCheckpointTest.php',
    __DIR__.'/Unit/Procurement/Extraction/MissingLinkageTest.php',
    __DIR__.'/Unit/Procurement/Extraction/Order421ArithmeticTest.php',
    __DIR__.'/Unit/Procurement/Extraction/PreparedReferenceTest.php',
    __DIR__.'/Unit/Procurement/Extraction/ReferenceBundleTest.php',
    __DIR__.'/Unit/Procurement/Extraction/StoredDocumentSlicesTest.php',
    __DIR__.'/Unit/Procurement/Extraction/TechSpecAnalyzerSummaryTest.php',
    __DIR__.'/Unit/Procurement/Extraction/Tracks/AuthorizedRepairMergerTest.php',
    __DIR__.'/Unit/Procurement/Extraction/Verification/VerifiableRowTest.php',
    __DIR__.'/Unit/Procurement/Extraction/Verification/VerificationResultRegressionTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/CanonicalUnitTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/DocumentValueLookupTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/FlowEstimateParserTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/FlowRecoveryTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/FlowTextTableTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/FragmentManifestTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/IrFramesTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/OfficeImageReaderTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/PiiRedactorTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/RegionReviewTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/RegionTablesTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/TechSpecProposalTest.php',
    __DIR__.'/Unit/Procurement/Intelligence/TechSpecReviewBuilderTest.php',
    __DIR__.'/Unit/Procurement/Network/ProxySlotBudgetTest.php',
    __DIR__.'/Unit/Procurement/Network/Proxyma/CallerPayloadTest.php',
    __DIR__.'/Unit/Procurement/Network/Proxyma/ProviderAdmissionPolicyTest.php',
    __DIR__.'/Unit/Procurement/Parsing/SafeRegexBoundaryTest.php',
    __DIR__.'/Unit/Procurement/Process/Execution/AuthoritySnapshotTest.php',
    __DIR__.'/Unit/Procurement/Process/Execution/CheckpointCodecTest.php',
    __DIR__.'/Unit/Procurement/Process/Execution/ProcessCodecTest.php',
    __DIR__.'/Unit/Procurement/Process/Execution/ProcessExecutionPolicyUnitTest.php',
    __DIR__.'/Unit/Procurement/Process/Recovery/DatabaseFailureClassifierTest.php',
    __DIR__.'/Unit/Procurement/Registry/EvalRowAlignmentTest.php',
    __DIR__.'/Unit/Procurement/Registry/ProcurementStatusTest.php',
    __DIR__.'/Unit/Procurement/Screening/ExtractionRoutePolicyTest.php',
    __DIR__.'/Unit/Procurement/Screening/StoredScreeningResultTest.php',
    __DIR__.'/Unit/Reference/ClassifierImporterValidationTest.php',
    __DIR__.'/Unit/Scripts/SetupRuVdsProxyScriptTest.php',
    __DIR__.'/Unit/Support/BaselineEntrypointTest.php',
    __DIR__.'/Unit/Support/BoundedStreamHasherTest.php',
    __DIR__.'/Unit/Support/MemoryLimitTest.php',
    __DIR__.'/Unit/Support/NativeFileHandlesTest.php',
    __DIR__.'/Unit/Support/ScenarioTransfersInventoryTest.php',
    __DIR__.'/Unit/Support/SchemaContractTest.php',
    __DIR__.'/Unit/Support/SchemaInventoryRenderTest.php',
    __DIR__.'/Unit/Support/TestIdentityTest.php',
    __DIR__.'/Unit/Support/TiaFixtureAlphaTest.php',
    __DIR__.'/Unit/Support/TiaFixtureBetaTest.php',
    __DIR__.'/Unit/Telemetry/SecretRedactorTest.php',
];
$applicationUnits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/Unit')) as $file) {
    if ($file->isFile() && $file->getExtension() === 'php' && ! in_array($file->getPathname(), $standalone, true)) {
        $applicationUnits[] = $file->getPathname();
    }
}
pest()->extend(TestCase::class)->in(...$applicationUnits);

// Integration scenarios commit and start OS processes: under a parallel token they get that worker's database.
pest()->extend(TestCase::class)
    ->use(RoutesToTokenDatabase::class)
    ->in('Integration');

// Keep the original transaction wrapper for the serial pipeline. Shards use their token database.
if (! TestIdentity::fromEnvironment()->isParallel()) {
    pest()->use(RefreshTestDatabase::class)
        ->in('Integration/Procurement/E2e/ProcessPipelineE2eTest.php');
}

pest()->beforeEach(function (): void {
    app(ProviderCodecs::class)->register('fixture-provider', new GeminiWireCodec);
})->in('Feature', 'Integration', ...$applicationUnits);

pest()->tia()->locally()->baselined();

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/
