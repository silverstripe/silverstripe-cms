<?php

namespace SilverStripe\CMS\Tests\Behaviour;

use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Mink\Element\DocumentElement;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Selector\Xpath\Escaper;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverBy;
use PHPUnit\Framework\Assert;
use SilverStripe\BehatExtension\Context\BasicContext;
use SilverStripe\BehatExtension\Context\FixtureContext as BehatFixtureContext;
use SilverStripe\BehatExtension\Utility\StepHelper;
use SilverStripe\MinkFacebookWebDriver\FacebookWebDriver;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\Deprecation;
use SilverStripe\Dev\FixtureBlueprint;
use SilverStripe\Versioned\Versioned;

/**
 * Context used to create fixtures in the SilverStripe ORM.
 */
class FixtureContext extends BehatFixtureContext
{
    use StepHelper;

    /**
     * @var BasicContext
     */
    protected $basicContext;


    /** @BeforeScenario */
    public function gatherContexts(BeforeScenarioScope $scope)
    {
        $this->basicContext = $scope->getEnvironment()->getContext(BasicContext::class);
    }

    protected function scaffoldDefaultFixtureFactory()
    {
        $factory = parent::scaffoldDefaultFixtureFactory();

        // Use blueprints which auto-publish all subclasses of SiteTree
        foreach (ClassInfo::subclassesFor(SiteTree::class) as $class) {
            $blueprint = Injector::inst()->create(FixtureBlueprint::class, $class);
            $blueprint->addCallback('afterCreate', function ($obj, $identifier, &$data, &$fixtures) {
                /** @var SiteTree $obj */
                $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
            });
            $factory->define($class, $blueprint);
        }

        return $factory;
    }

    /**
     * Find or create a redirector page and link to another existing page.
     * Example: Given a "page" "My Redirect" which redirects to a "page" "Page 1"
     *
     * @Given /^(?:(an|a|the) )"(?<type>[^"]+)" "(?<id>[^"]+)" (:?which )?redirects to (?:(an|a|the) )"(?<targetType>[^"]+)" "(?<targetId>[^"]+)"$/
     * @param string $type
     * @param string $id
     * @param string $targetType
     * @param string $targetId
     */
    public function stepCreateRedirectorPage($type, $id, $targetType, $targetId)
    {
        $class = RedirectorPage::class;
        $targetClass = $this->convertTypeToClass($targetType);

        $targetObj = $this->fixtureFactory->get($targetClass, $targetId);
        if (!$targetObj) {
            $targetObj = $this->fixtureFactory->get($targetClass, $targetId);
        }

        $fields = ['LinkToID' => $targetObj->ID];
        /** @var RedirectorPage $obj */
        $obj = $this->fixtureFactory->get($class, $id);
        if ($obj) {
            $obj->update($fields);
        } else {
            $obj = $this->fixtureFactory->createObject($class, $id, $fields);
        }
        $obj->write();
        $obj->copyVersionToStage(Versioned::DRAFT, Versioned::LIVE);
    }

    // These functions should be in a FeatureContext, however framework FeatureContext is already
    // loaded and adding another FeatureContext within CMS that extends SilverStripeContext will
    // expose duplicate functions to behat e.g. FillField

    /**
     * @When /^I see the "([^"]+)" element$/
     * @param $selector
     */
    public function iSeeTheElement($selector)
    {
        /** @var DocumentElement $page */
        $page = $this->getMainContext()->getSession()->getPage();
        $element = $page->find('css', $selector);

        Assert::assertNotNull($element, sprintf('Element %s not found', $selector));
    }

    /**
     * Checks the value of an attribute on the specified radio button
     *
     * @Given /^I see the "([^"]*)" radio button "([^"]*)" attribute equals "([^"]*)"$/
     * @param string $radioLabel
     * @param string $attribute
     * @param string $value
     */
    public function iSeeTheRadioButtonAttributeEquals($radioLabel, $attribute, $value)
    {
        /** @var NodeElement $radioButton */
        $session = $this->getMainContext()->getSession();
        $radioButton = $session->getPage()->find('named', [
            'radio',
            $this->getMainContext()->getXpathEscaper()->escapeLiteral($radioLabel)
        ]);
        Assert::assertNotNull($radioButton);
        Assert::assertEquals($value, $radioButton->getAttribute($attribute));
    }

    /**
     * Checks the specified radio button has a specific boolean attribute
     *
     * @Given /^I see the "([^"]*)" radio button has boolean attribute "([^"]*)"$/
     * @param string $radioLabel
     * @param string $attribute
     */
    public function iSeeTheRadioButtonHasBooleanAttribute($radioLabel, $attribute)
    {
        /** @var NodeElement $radioButton */
        $session = $this->getMainContext()->getSession();
        $radioButton = $session->getPage()->find('named', [
            'radio',
            $this->getMainContext()->getXpathEscaper()->escapeLiteral($radioLabel)
        ]);
        Assert::assertNotNull($radioButton);
        Assert::assertTrue(
            $radioButton->hasAttribute($attribute),
            "Radio button $radioLabel has no attribute $attribute"
        );
        Assert::assertEquals(
            '',
            $radioButton->getAttribute($attribute),
            "$attribute attribute on radio button $radioLabel is not a boolean attribute"
        );
    }

    /**
     * e.g. --PageOne,--PageTwo,---PageTwoChild,--PageThree
     *
     * @Then /^the site tree order should be "(.+?)"$/
     * @param string $label
     */
    public function theSiteTreeOrderShouldBe($expected)
    {
        $js = <<<JS
            jQuery('.cms-tree-view .tree-view__item > .tree-view__link > .tree-view__title')
                .map((i, el) => {
                    let d = '-';
                    jQuery(el).parents('.tree-view__item').each(() => d += '-');
                    return d + jQuery(el).text();
                })
                .get()
                .join()
JS;
        $actual = $this->getMainContext()->getSession()->evaluateScript($js);
        Assert::assertEquals($expected, $actual);
    }

    /**
     * Drag a page in the page tree with the mouse to the top, middle or bottom of the row of another page.
     *
     * The tree drops the page before, inside or after the other page. Example:
     * When I drag the page "One" to the bottom of the page "Two".
     *
     * Both rows must be in view, because the step moves the pointer by offsets and does not scroll.
     *
     * @When /^I drag the page "([^"]+)" to the (top|middle|bottom) of the page "([^"]+)"$/
     */
    public function iDragThePageToThePartOfThePage(string $title, string $part, string $targetTitle): void
    {
        $driver = $this->getMainContext()->getSession()->getDriver();
        Assert::assertInstanceOf(FacebookWebDriver::class, $driver, 'Dragging a page needs a real browser');
        $webDriver = $driver->getWebDriver();
        $source = $webDriver->findElement(WebDriverBy::xpath($this->getTreeLinkXpath($title)));
        $target = $webDriver->findElement(WebDriverBy::xpath($this->getTreeLinkXpath($targetTitle)));
        // Both positions are read before the drag starts. A move to an element during the drag can scroll the page
        // under dnd-kit, which measured the rows when the drag started.
        $sourceCentre = $this->getElementCentre($source);
        $targetCentre = $this->getElementCentre($target);
        $edge = (int) floor($target->getSize()->getHeight() / 2) - 2;
        $yOffset = ['top' => -$edge, 'middle' => 0, 'bottom' => $edge][$part];
        $xMove = $targetCentre[0] - $sourceCentre[0];
        $yMove = $targetCentre[1] + $yOffset - $sourceCentre[1];
        // The first move starts the drag, which waits for the pointer to travel a few pixels. The tree reads the place
        // under the pointer on the next animation frame, so each step waits before the next.
        $steps = [
            fn ($actions) => $actions->clickAndHold($source),
            fn ($actions) => $actions->moveByOffset(0, 10),
            fn ($actions) => $actions->moveByOffset($xMove, $yMove - 11),
            fn ($actions) => $actions->moveByOffset(0, 1),
            fn ($actions) => $actions->release(),
        ];
        foreach ($steps as $step) {
            $step($webDriver->action())->perform();
            usleep(200000);
        }
    }

    /**
     * @return array{int, int}
     */
    private function getElementCentre(RemoteWebElement $element): array
    {
        $location = $element->getLocation();
        $size = $element->getSize();
        return [
            (int) round($location->getX() + $size->getWidth() / 2),
            (int) round($location->getY() + $size->getHeight() / 2),
        ];
    }

    private function getTreeLinkXpath(string $title): string
    {
        $literal = (new Escaper())->escapeLiteral($title);
        return "//*[contains(@class, 'cms-tree-view')]//a[contains(@class, 'tree-view__link')]"
            . "[.//*[contains(@class, 'tree-view__title')][normalize-space(.) = $literal]]";
    }
}
