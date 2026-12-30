<?php
namespace kabachello\Shopper\Tests\PHPUnit\Unit\ETL;

use kabachello\Shopper\ETLPrototypes\OfferAiEnrichment;
use PHPUnit\Framework\TestCase;

/**
 * Revision-aware model identity without a Workbench or database.
 */
class ProductModelRevisionTest extends TestCase
{
    /**
     * Shared numbers and identical technical variants must not merge revisions.
     */
    public function testDifferentRevisionsDoNotMatchByNumberOrName() : void
    {
        foreach (['code', null] as $number) {
            $this->assertNull($this->match(
                [$this->model('pre-facelift', $number)],
                $this->answer('facelift 2021', $number)
            ));
        }
    }

    /**
     * An explicit ID is not authoritative when the revision conflicts.
     */
    public function testExistingIdCannotBypassRevisionIdentity() : void
    {
        $answer = $this->answer('facelift 2021');
        $answer['existing_model_id'] = 7;
        $this->assertNull($this->match([$this->model('pre-facelift')], $answer));
        $this->assertSame(8, $this->match([
            $this->model('pre-facelift'),
            array_replace($this->model('facelift 2021'), ['id' => 8])
        ], $answer));
    }

    /**
     * Unknown revision is neither pre-facelift nor any other known revision.
     */
    public function testKnownAndUnknownRevisionsStaySeparate() : void
    {
        foreach ([[null, 'facelift'], ['facelift', null]] as [$known, $identified]) {
            $answer = $this->answer($identified);
            $answer['existing_model_id'] = 7;
            $this->assertNull($this->match([$this->model($known)], $answer));
        }
    }

    /**
     * Canonical revision names are compared without case or whitespace noise.
     */
    public function testSameRevisionReusesKnownModel() : void
    {
        $this->assertSame(7, $this->match(
            [$this->model('Facelift 2021')],
            $this->answer("  facelift   2021  ")
        ));
        $answer = ['existing_model_id' => '7', 'model_revision' => 'FACELIFT 2021'];
        $this->assertSame(7, $this->match([$this->model('facelift 2021')], $answer));
    }

    /**
     * Legacy models without revision remain reusable for unknown revisions.
     */
    public function testLegacyUnknownRevisionsStillMatch() : void
    {
        $model = $this->model(null);
        unset($model['model_revision']);
        $this->assertSame(7, $this->match([$model], $this->answer(null)));
        $this->assertSame(7, $this->match([$model], $this->answer('  ')));
    }

    /**
     * @param string|null $revision
     * @param string|null $number
     * @return array
     */
    private function model(?string $revision, ?string $number = 'code') : array
    {
        return [
            'id' => 7, 'model_name' => '5008 II', 'manufacturer__name' => 'Peugeot',
            'model_suffix' => '1.2 Hybrid', 'model_number' => $number, 'model_revision' => $revision
        ];
    }

    /**
     * @param string|null $revision
     * @param string|null $number
     * @return array
     */
    private function answer(?string $revision, ?string $number = 'code') : array
    {
        $answer = $this->model($revision, $number);
        $answer['manufacturer'] = $answer['manufacturer__name'];
        unset($answer['id'], $answer['manufacturer__name']);
        return $answer;
    }

    /**
     * Calls the pure protected matching helper, without constructing an ETL step.
     *
     * @param array[] $models
     * @param array $answer
     * @return mixed|null
     */
    private function match(array $models, array $answer)
    {
        $method = new \ReflectionMethod(OfferAiEnrichment::class, 'findMatchingProductModelId');
        $method->setAccessible(true);
        return $method->invoke(null, $models, $answer);
    }
}
