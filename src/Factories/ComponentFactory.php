<?php
namespace Apie\HtmlBuilders\Factories;

use Apie\Cms\MenuStructure\MainMenuBuilder;
use Apie\Core\Actions\ActionResponse;
use Apie\Core\Attributes\Context;
use Apie\Core\BoundedContext\BoundedContextHashmap;
use Apie\Core\BoundedContext\BoundedContextId;
use Apie\Core\Context\ApieContext;
use Apie\Core\ContextConstants;
use Apie\Core\Datalayers\ApieDatalayerWithFilters;
use Apie\Core\Datalayers\Lists\PaginatedResult;
use Apie\Core\Entities\EntityInterface;
use Apie\Core\Enums\RequestMethod;
use Apie\Core\Lists\StringSet;
use Apie\Core\Session\CsrfTokenProvider;
use Apie\Core\Translator\ValueObjects\BrowserTitle;
use Apie\Core\Utils\EntityUtils;
use Apie\Core\ValueObjects\Utils;
use Apie\HtmlBuilders\Columns\ColumnSelector;
use Apie\HtmlBuilders\Components\Dashboard\RawContents;
use Apie\HtmlBuilders\Components\Forms\Csrf;
use Apie\HtmlBuilders\Components\Forms\Form;
use Apie\HtmlBuilders\Components\Forms\PolymorphicForm;
use Apie\HtmlBuilders\Components\Forms\RemoveConfirm;
use Apie\HtmlBuilders\Components\Layout;
use Apie\HtmlBuilders\Components\Layout\MenuItem;
use Apie\HtmlBuilders\Components\Resource\Detail;
use Apie\HtmlBuilders\Components\Resource\FilterColumns;
use Apie\HtmlBuilders\Components\Resource\Overview;
use Apie\HtmlBuilders\Components\Resource\Pagination;
use Apie\HtmlBuilders\Components\Resource\ResourceActionList;
use Apie\HtmlBuilders\Components\Resource\SingleResourceActionList;
use Apie\HtmlBuilders\Configuration\ApplicationConfiguration;
use Apie\HtmlBuilders\Enums\LayoutEnum;
use Apie\HtmlBuilders\Interfaces\ComponentInterface;
use Apie\HtmlBuilders\Lists\ComponentHashmap;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use ReflectionMethod;
use Stringable;

class ComponentFactory
{
    private ColumnSelector $columnSelector;

    public function __construct(
        private readonly ApplicationConfiguration $applicationConfiguration,
        private readonly BoundedContextHashmap $boundedContextHashmap,
        private readonly FormComponentFactory $formComponentFactory,
        private readonly FieldDisplayComponentFactory $fieldDisplayComponentFactory,
        private readonly ResourceActionFactory $resourceActionFactory,
        private readonly ?MainMenuBuilder $mainMenuFactory = null,
        ?ColumnSelector $columnSelector = null
    ) {
        $this->columnSelector = $columnSelector ?? new ColumnSelector();
    }

    public function createRawContents(Stringable|string $dashboardContents): ComponentInterface
    {
        return new RawContents($dashboardContents);
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $className
     */
    public function createResource(
        ActionResponse $actionResponse,
        ReflectionClass $className,
        ?BoundedContextId $boundedContextId
    ): ComponentInterface {
        assert($actionResponse->result instanceof EntityInterface);
        $id = $actionResponse->apieContext->getContext(ContextConstants::RESOURCE_ID);
        $configuration = $this->applicationConfiguration->createConfiguration(
            $actionResponse->apieContext,
            $this->boundedContextHashmap,
            $boundedContextId
        );
        $actionList = $this->resourceActionFactory->createResourceActionForDetail(
            $actionResponse->result,
            $className,
            $actionResponse->apieContext
        );
        $resourceActionList = new SingleResourceActionList(
            $configuration,
            $actionList,
            $id
        );
        return $this->createWrapLayout(
            BrowserTitle::createResourceDetail($boundedContextId, $className, (string) $id),
            $boundedContextId,
            $actionResponse->apieContext,
            new Detail(
                $actionResponse->result,
                $resourceActionList,
                $this->fieldDisplayComponentFactory->createDisplayFor($actionResponse->result, $actionResponse->apieContext)
            )
        );
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $className
     */
    public function createResourceOverview(
        ActionResponse $actionResponse,
        ReflectionClass $className,
        ?BoundedContextId $boundedContextId
    ): ComponentInterface {
        assert($actionResponse->result instanceof PaginatedResult);
        $listData = Utils::toArray($actionResponse->getResultAsNativeData()['list']);
        $columns = $this->columnSelector->getColumns($className, $actionResponse->apieContext);
        $pagination = $this->createRawContents('');
        if ($actionResponse->result->totalCount > $actionResponse->result->pageSize) {
            $pagination = new Pagination($actionResponse->result);
        }
        $configuration = $this->applicationConfiguration->createConfiguration(
            $actionResponse->apieContext,
            $this->boundedContextHashmap,
            $boundedContextId
        );
        $filterColumns = $this->createFilterColumns($className, $actionResponse->apieContext);

        $actionList = new ResourceActionList(
            $configuration,
            $this->resourceActionFactory->createResourceActionForOverview($className, $actionResponse->apieContext),
            $filterColumns
        );
        return $this->createWrapLayout(
            BrowserTitle::createResourceOverview($boundedContextId, $className),
            $boundedContextId,
            $actionResponse->apieContext,
            new Overview($listData, $columns, $actionList, $pagination)
        );
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $className
     */
    public function createFilterColumns(ReflectionClass $className, ApieContext $apieContext): ComponentInterface
    {
        $searchFilters = [];
        if ($apieContext->hasContext(RequestInterface::class)) {
            $request = $apieContext->getContext(RequestInterface::class);
            assert($request instanceof RequestInterface);
            $query = $request->getUri()->getQuery();
            parse_str($query, $searchFilters);
        }
        if ($apieContext->hasContext(ApieDatalayerWithFilters::class) && $apieContext->hasContext(ContextConstants::BOUNDED_CONTEXT_ID)) {
            $datalayer = $apieContext->getContext(ApieDatalayerWithFilters::class);
            assert($datalayer instanceof ApieDatalayerWithFilters);
            $boundedContextId = $apieContext->getContext(ContextConstants::BOUNDED_CONTEXT_ID);
            $filterColumns = $datalayer->getFilterColumns($className, new BoundedContextId($boundedContextId));
            return new FilterColumns($filterColumns, $searchFilters['search'] ?? '', Utils::toArray($searchFilters['query'] ?? []));
        }
        return new FilterColumns(new StringSet(), $searchFilters['search'] ?? '', []);
    }

    public function createWrapLayout(
        BrowserTitle $pageTitle,
        ?BoundedContextId $boundedContextId,
        ApieContext $context,
        ComponentInterface $contents,
        LayoutEnum $layoutEnum = LayoutEnum::LAYOUT
    ): ComponentInterface {
        if ($layoutEnum === LayoutEnum::SIDEBAR) {
            return $contents;
        }
        $configuration = $this->applicationConfiguration->createConfiguration($context, $this->boundedContextHashmap, $boundedContextId);
        $menu = $this->mainMenuFactory?->buildMenu(
            $context,
            $boundedContextId,
        );

        return new Layout(
            $pageTitle,
            $configuration,
            $contents,
            $menu ? new MenuItem($menu, [], 0, 0, $configuration->getContextUrl('/')) : new RawContents('No menu?'),
        );
    }

    public function createFormForMethod(
        BrowserTitle $pageTitle,
        ReflectionMethod $method,
        ?BoundedContextId $boundedContextId,
        ApieContext $context,
        LayoutEnum $layoutEnum = LayoutEnum::LAYOUT
    ): ComponentInterface {
        /** @var CsrfTokenProvider $csrfTokenProvider */
        $csrfTokenProvider = $context->getContext(CsrfTokenProvider::class);
        $csrfToken = $csrfTokenProvider->createToken();
        $formFields = ['_csrf' => new Csrf($csrfToken)];
        $filledIn = $context->hasContext(ContextConstants::RAW_CONTENTS)
            ? $context->getContext(ContextConstants::RAW_CONTENTS)
            : null;
        $formBuildContext = $this->formComponentFactory->createFormBuildContext($context, Utils::toArray($filledIn));
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->getAttributes(Context::class)) {
                continue;
            }
            $formFields[$parameter->name] = $this->formComponentFactory->createFromParameter($parameter, $formBuildContext);
        }
        return $this->createWrapLayout(
            $pageTitle,
            $boundedContextId,
            $context,
            new Form(
                RequestMethod::POST,
                $formBuildContext->getValidationError(),
                $formBuildContext->getValidationErrorsInContext(),
                $filledIn,
                $formBuildContext->isMultipart(),
                ...$formFields
            ),
            $layoutEnum
        );
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $class
     */
    public function createFormForResourceRemoval(
        ReflectionClass $class,
        ?BoundedContextId $boundedContextId,
        ApieContext $context,
        LayoutEnum $layoutEnum = LayoutEnum::LAYOUT
    ): ComponentInterface {
        $pageTitle = BrowserTitle::createResourceRemove($boundedContextId, $class);
        $filledIn = $context->hasContext(ContextConstants::RAW_CONTENTS)
            ? $context->getContext(ContextConstants::RAW_CONTENTS)
            : null;
        /** @var CsrfTokenProvider $csrfTokenProvider */
        $csrfTokenProvider = $context->getContext(CsrfTokenProvider::class);
        $csrfToken = $csrfTokenProvider->createToken();

        $formBuildContext = $this->formComponentFactory->createFormBuildContext($context, Utils::toArray($filledIn));
        return $this->createWrapLayout(
            $pageTitle,
            $boundedContextId,
            $context,
            new Form(
                RequestMethod::POST,
                $formBuildContext->getValidationError(),
                $formBuildContext->getValidationErrorsInContext(),
                null,
                $formBuildContext->isMultipart(),
                new RemoveConfirm($class),
                new Csrf($csrfToken)
            ),
            $layoutEnum
        );
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $class
     */
    public function createFormForResourceCreation(
        ReflectionClass $class,
        ?BoundedContextId $boundedContextId,
        ApieContext $context,
        LayoutEnum $layoutEnum = LayoutEnum::LAYOUT
    ): ComponentInterface {
        $pageTitle = BrowserTitle::createResourceCreate($boundedContextId, $class);
        $filledIn = $context->hasContext(ContextConstants::RAW_CONTENTS)
            ? $context->getContext(ContextConstants::RAW_CONTENTS)
            : null;
        /** @var CsrfTokenProvider $csrfTokenProvider */
        $csrfTokenProvider = $context->getContext(CsrfTokenProvider::class);
        $csrfToken = $csrfTokenProvider->createToken();

        $formBuildContext = $this->formComponentFactory->createFormBuildContext($context, Utils::toArray($filledIn));
        if (EntityUtils::isPolymorphicEntity($class)) {
            $subClasses = EntityUtils::getDiscriminatorClasses($class);
            $subForms = [];
            foreach ($subClasses as $subClass) {
                $subForms[$subClass->getShortName()] = $this->formComponentFactory->createFromClass(
                    $subClass,
                    $formBuildContext
                );
            }
            return $this->createWrapLayout(
                $pageTitle,
                $boundedContextId,
                $context,
                new PolymorphicForm(
                    RequestMethod::POST,
                    $class,
                    $formBuildContext->getValidationError(),
                    [], // TODO
                    $filledIn,
                    $formBuildContext->isMultipart(),
                    new Csrf($csrfToken),
                    new ComponentHashmap($subForms)
                ),
                $layoutEnum
            );
        }
        $form = $this->formComponentFactory->createFromClass($class, $formBuildContext);
        return $this->createWrapLayout(
            $pageTitle,
            $boundedContextId,
            $context,
            new Form(
                RequestMethod::POST,
                $formBuildContext->getValidationError(),
                $formBuildContext->getValidationErrorsInContext(),
                $filledIn,
                $formBuildContext->isMultipart(),
                new Csrf($csrfToken),
                $form
            ),
            $layoutEnum
        );
    }

    /**
     * @param ReflectionClass<covariant EntityInterface> $class
     */
    public function createFormForResourceModification(
        ReflectionClass $class,
        ?BoundedContextId $boundedContextId,
        ApieContext $context,
        LayoutEnum $layoutEnum = LayoutEnum::LAYOUT
    ): ComponentInterface {
        $pageTitle = BrowserTitle::createResourceModify($boundedContextId, $class);
        $filledIn = $context->hasContext(ContextConstants::RAW_CONTENTS)
            ? $context->getContext(ContextConstants::RAW_CONTENTS)
            : null;
        /** @var CsrfTokenProvider $csrfTokenProvider */
        $csrfTokenProvider = $context->getContext(CsrfTokenProvider::class);
        $csrfToken = $csrfTokenProvider->createToken();

        $formBuildContext = $this->formComponentFactory->createFormBuildContext($context, Utils::toArray($filledIn));
        if (EntityUtils::isPolymorphicEntity($class)) {
            $subClasses = EntityUtils::getDiscriminatorClasses($class);
            $subForms = [];
            foreach ($subClasses as $subClass) {
                $subForms[$subClass->getShortName()] = $this->formComponentFactory->createFromClass(
                    $subClass,
                    $formBuildContext
                );
            }
            return $this->createWrapLayout(
                $pageTitle,
                $boundedContextId,
                $context,
                new PolymorphicForm(
                    RequestMethod::POST,
                    $class,
                    $formBuildContext->getValidationError(),
                    [], // TODO
                    $filledIn,
                    $formBuildContext->isMultipart(),
                    new Csrf($csrfToken),
                    new ComponentHashmap($subForms)
                ),
                $layoutEnum
            );
        }
        $form = $this->formComponentFactory->createFromClass($class, $formBuildContext);
        return $this->createWrapLayout(
            $pageTitle,
            $boundedContextId,
            $context,
            new Form(
                RequestMethod::POST,
                $formBuildContext->getValidationError(),
                $formBuildContext->getValidationErrorsInContext(),
                $filledIn,
                $formBuildContext->isMultipart(),
                new Csrf($csrfToken),
                $form
            ),
            $layoutEnum
        );
    }
}
