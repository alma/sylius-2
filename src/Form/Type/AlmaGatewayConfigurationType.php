<?php

declare(strict_types=1);

namespace Alma\Sylius\Form\Type;

use Alma\Sylius\Api\ApiKeyValidationError;
use Alma\Sylius\Api\ApiKeyValidationResult;
use Alma\Sylius\Api\ApiKeyValidator;
use Alma\Sylius\Api\FeePlansFetcher;
use Alma\Sylius\Api\FeePlansFetchFailedException;
use Alma\Sylius\CartWidget\CartWidgetPosition;
use Alma\Sylius\Checkout\GroupDisplayTextsResolver;
use Alma\Sylius\Checkout\PlanGroup;
use Alma\Sylius\Entity\AlmaConfiguration;
use Alma\Sylius\Exclusion\ExclusionMessageResolver;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Locale\Provider\LocaleProviderInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Configuration form embedded in the Sylius PaymentMethod admin form via the
 * `sylius.gateway_configuration_type` tag (type=alma).
 *
 * Sylius binds this form to the `config` JSON of the PaymentMethod's gatewayConfig
 * (data is an array, not an entity).
 *
 * Event lifecycle (cf. canonical specs/module-configuration + specs-sylius/module-configuration):
 *
 * - PRE_SET_DATA: fetch fresh fee plans from Alma using the persisted active-mode
 *   key and persist them when they changed; inject per-plan dynamic fields (enable + min/max override); snapshot the
 *   previous config so PRE_SUBMIT can restore failed fields.
 * - PRE_SUBMIT: validate newly-submitted API keys, run the cross-merchant check,
 *   restore failed fields to their previously persisted value in the RAW data,
 *   defer errors to POST_SUBMIT. The model data is not touched here yet.
 * - SUBMIT: model data is now bound from the raw submitted array. Compute and
 *   write the derived keys (`merchant_id`, `fee_plans`, `fee_plan_overrides`)
 *   that are NOT declared as form fields. Collect dynamic field values to
 *   build the clean overrides map (clamping out-of-range values). On the
 *   save that takes the merchant from zero valid API keys to at least one,
 *   with `fee_plan_overrides` still empty, auto-enable `general_3_0_0` if
 *   it's present and allowed — one-time, since writing that entry is what
 *   keeps this branch from running again.
 * - POST_SUBMIT: surface deferred validation errors on the right fields and
 *   push deferred clamp warnings to the flash bag.
 *
 * Encryption is handled by {@see \Alma\Sylius\EventListener\AlmaGatewayConfigCryptoListener}
 * at the Doctrine layer — the form sees and writes cleartext keys.
 */
/** @extends AbstractType<array<string, mixed>> */
final class AlmaGatewayConfigurationType extends AbstractType
{
    private const DEFAULT_FEE_PLAN_KEY = 'general_3_0_0';
    private const DISPLAY_TITLE_MAX_LENGTH = 50;
    private const DISPLAY_DESCRIPTION_MAX_LENGTH = 150;
    private const EXCLUSION_MESSAGE_MAX_LENGTH = 150;

    public function __construct(
        private readonly ApiKeyValidator $apiKeyValidator,
        private readonly FeePlansFetcher $feePlansFetcher,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requestStack,
        private readonly GroupDisplayTextsResolver $displayTextsResolver,
        private readonly LocaleProviderInterface $localeProvider,
        private readonly ExclusionMessageResolver $exclusionMessageResolver,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $previousConfig = [];
        $latestFeePlans = [];
        $validation = ['live' => null, 'test' => null];
        $deferredErrors = ['fields' => [], 'form' => null];
        $deferredFlash = [];

        $builder
            ->add('api_key_live', TextType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.api_key_live',
            ])
            ->add('api_key_test', TextType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.api_key_test',
            ])
            ->add('api_mode', ChoiceType::class, [
                'label' => 'alma_sylius.form.configuration.api_mode',
                'choices' => [
                    'alma_sylius.form.configuration.mode.live' => AlmaConfiguration::MODE_LIVE,
                    'alma_sylius.form.configuration.mode.test' => AlmaConfiguration::MODE_TEST,
                ],
                'expanded' => false,
                'multiple' => false,
            ])
            ->add('in_page_enabled', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.in_page_enabled',
                'help' => 'alma_sylius.form.configuration.in_page_enabled_help',
            ])
            ->add('unified_payment_button_enabled', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.unified_payment_button_enabled',
                'help' => 'alma_sylius.form.configuration.unified_payment_button_enabled_help',
            ])
            ->add('product_widget_enabled', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.product_widget_enabled',
            ])
            ->add('cart_widget_enabled', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.cart_widget.enabled',
            ])
            ->add('cart_widget_position', ChoiceType::class, [
                'label' => 'alma_sylius.form.configuration.cart_widget.position.label',
                'choices' => array_combine(
                    array_map(
                        static fn (string $position): string => 'alma_sylius.form.configuration.cart_widget.position.' . $position,
                        CartWidgetPosition::ALL,
                    ),
                    CartWidgetPosition::ALL,
                ),
                'empty_data' => CartWidgetPosition::DEFAULT,
            ])
            ->add('cart_widget_monochrome', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.cart_widget.monochrome',
            ])
            ->add('cart_widget_hide_border', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.cart_widget.hide_border',
            ])
            ->add('cart_widget_transition_delay', IntegerType::class, [
                'label' => 'alma_sylius.form.configuration.cart_widget.transition_delay',
                'help' => 'alma_sylius.form.configuration.cart_widget.transition_delay_help',
                'attr' => ['min' => AlmaConfiguration::MIN_CART_WIDGET_TRANSITION_DELAY, 'step' => 1],
                'invalid_message' => 'alma_sylius.form.error.cart_widget_transition_delay',
                'empty_data' => (string) AlmaConfiguration::DEFAULT_CART_WIDGET_TRANSITION_DELAY,
                // The PaymentMethod admin form validates the `sylius` group only.
                'constraints' => [
                    new GreaterThanOrEqual(
                        value: AlmaConfiguration::MIN_CART_WIDGET_TRANSITION_DELAY,
                        message: 'alma_sylius.form.error.cart_widget_transition_delay',
                        groups: ['Default', 'sylius'],
                    ),
                ],
            ])
            ->add('cart_widget_show_if_not_eligible', CheckboxType::class, [
                'required' => false,
                'label' => 'alma_sylius.form.configuration.cart_widget.show_if_not_eligible',
            ])
        ;

        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            function (FormEvent $event) use (&$previousConfig, &$latestFeePlans): void {
                $config = $this->normalizeConfig($event->getData());
                if (!\in_array($config['api_mode'] ?? null, AlmaConfiguration::MODES, true)) {
                    $config['api_mode'] = AlmaConfiguration::MODE_TEST;
                }
                $config['product_widget_enabled'] = (bool) ($config['product_widget_enabled'] ?? true);
                $config['in_page_enabled'] = \array_key_exists('in_page_enabled', $config)
                    ? $config['in_page_enabled'] === true
                    : $this->isCreationForm($event->getForm());
                $config['unified_payment_button_enabled'] = ($config['unified_payment_button_enabled'] ?? false) === true;
                $config = $this->withCartWidgetDefaults($config);
                $previousConfig = $config;

                $freshFeePlans = $this->fetchFeePlans($config);
                if ($freshFeePlans !== null) {
                    $this->persistFeePlans($event->getForm(), $freshFeePlans);
                }
                $latestFeePlans = $freshFeePlans ?? $this->fallbackFeePlans($config);
                $config['fee_plans'] = $latestFeePlans;

                $this->addFeePlanOverrideFields(
                    $event->getForm(),
                    $latestFeePlans,
                    $config['fee_plan_overrides'] ?? [],
                );

                $this->addDisplayTextFields(
                    $event->getForm(),
                    \is_array($config['display_texts'] ?? null) ? $config['display_texts'] : [],
                );

                $this->addExclusionMessageFields(
                    $event->getForm(),
                    \is_array($config['exclusion_messages'] ?? null) ? $config['exclusion_messages'] : [],
                );

                $event->setData($config);
            },
        );

        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            function (FormEvent $event) use (&$previousConfig, &$validation, &$deferredErrors): void {
                $submitted = \is_array($event->getData()) ? $event->getData() : [];

                $previousLive = $this->nonEmptyString($previousConfig['api_key_live'] ?? null);
                $previousTest = $this->nonEmptyString($previousConfig['api_key_test'] ?? null);
                $submittedLive = $this->nonEmptyString($submitted['api_key_live'] ?? null);
                $submittedTest = $this->nonEmptyString($submitted['api_key_test'] ?? null);

                $liveChanged = $submittedLive !== null && $submittedLive !== $previousLive;
                $testChanged = $submittedTest !== null && $submittedTest !== $previousTest;
                $bothPresent = $submittedLive !== null && $submittedTest !== null;

                $needLive = $liveChanged || ($bothPresent && $testChanged);
                $needTest = $testChanged || ($bothPresent && $liveChanged);

                $liveResult = $needLive && $submittedLive !== null
                    ? $this->apiKeyValidator->validate($submittedLive, AlmaConfiguration::MODE_LIVE)
                    : null;
                $testResult = $needTest && $submittedTest !== null
                    ? $this->apiKeyValidator->validate($submittedTest, AlmaConfiguration::MODE_TEST)
                    : null;

                $validation = ['live' => $liveResult, 'test' => $testResult];

                $fieldErrors = [];
                $formError = null;
                $fieldsToRestore = [];

                if ($liveResult !== null && !$liveResult->isSuccess()) {
                    $fieldErrors['api_key_live'] = $this->messageForError($liveResult->getError());
                    if ($liveChanged) {
                        $fieldsToRestore[] = 'api_key_live';
                    }
                }

                if ($testResult !== null && !$testResult->isSuccess()) {
                    $fieldErrors['api_key_test'] = $this->messageForError($testResult->getError());
                    if ($testChanged) {
                        $fieldsToRestore[] = 'api_key_test';
                    }
                }

                if (
                    $fieldErrors === []
                    && $bothPresent
                    && $liveResult?->isSuccess()
                    && $testResult?->isSuccess()
                    && $liveResult->getMerchantId() !== $testResult->getMerchantId()
                ) {
                    $formError = 'alma_sylius.form.error.cross_keys_merchant_mismatch';
                    if ($liveChanged) {
                        $fieldsToRestore[] = 'api_key_live';
                    }
                    if ($testChanged) {
                        $fieldsToRestore[] = 'api_key_test';
                    }
                }

                $deferredErrors = ['fields' => $fieldErrors, 'form' => $formError];

                foreach (array_unique($fieldsToRestore) as $field) {
                    $submitted[$field] = $previousConfig[$field] ?? '';
                }

                if (!\in_array($submitted['api_mode'] ?? null, AlmaConfiguration::MODES, true)) {
                    $submitted['api_mode'] = $previousConfig['api_mode'] ?? AlmaConfiguration::MODE_TEST;
                }

                $event->setData($submitted);
            },
        );

        $builder->addEventListener(
            FormEvents::SUBMIT,
            function (FormEvent $event) use (&$previousConfig, &$latestFeePlans, &$validation, &$deferredFlash): void {
                $data = \is_array($event->getData()) ? $event->getData() : [];

                $data['merchant_id'] = $this->resolveMerchantId(
                    $data,
                    $previousConfig,
                    $validation['live'] ?? null,
                    $validation['test'] ?? null,
                );

                $data['fee_plans'] = $latestFeePlans !== []
                    ? $latestFeePlans
                    : ($previousConfig['fee_plans'] ?? []);

                [$overrides, $warnings] = $this->collectOverrides(
                    $event->getForm(),
                    $data['fee_plans'],
                    $previousConfig['fee_plan_overrides'] ?? [],
                );

                if (
                    $data['merchant_id'] !== null
                    && $this->hadNoValidKeyBefore($previousConfig)
                    && ($previousConfig['fee_plan_overrides'] ?? []) === []
                ) {
                    $freshFeePlans = $this->refreshFeePlans($data);
                    $autoPlan = $freshFeePlans[self::DEFAULT_FEE_PLAN_KEY] ?? null;
                    if ($autoPlan !== null && ($autoPlan['allowed'] ?? false) === true) {
                        $data['fee_plans'] = $freshFeePlans;
                        $overrides[self::DEFAULT_FEE_PLAN_KEY] = [
                            'enabled' => true,
                            'override_min_purchase_amount' => null,
                            'override_max_purchase_amount' => null,
                        ];
                    }
                }

                $data['fee_plan_overrides'] = $overrides;
                $data['display_texts'] = $this->collectDisplayTexts($event->getForm());
                $data['exclusion_messages'] = $this->collectExclusionMessages($event->getForm());
                $deferredFlash = $warnings;

                $event->setData($data);
            },
        );

        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            function (FormEvent $event) use (&$deferredErrors, &$deferredFlash): void {
                $form = $event->getForm();

                foreach ($deferredErrors['fields'] as $field => $message) {
                    if ($form->has($field)) {
                        $form->get($field)->addError(new FormError($this->translator->trans($message)));
                    }
                }

                if (\is_string($deferredErrors['form'] ?? null)) {
                    $form->addError(new FormError($this->translator->trans($deferredErrors['form'])));
                }

                $data = $form->getData();
                if (($data['in_page_enabled'] ?? false) === true && ($data['unified_payment_button_enabled'] ?? false) === true) {
                    $form->addError(new FormError($this->translator->trans('alma_sylius.form.error.unified_payment_button_requires_off_site')));
                }

                if ($deferredFlash !== []) {
                    $session = $this->requestStack->getSession();
                    if ($session instanceof FlashBagAwareSessionInterface) {
                        foreach ($deferredFlash as $flash) {
                            $session->getFlashBag()->add('warning', $flash);
                        }
                    }
                }
            },
        );
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['display_locales'] = $this->localeProvider->getAvailableLocalesCodes();
        $view->vars['display_groups'] = $this->displaySlots();
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'empty_data' => static fn (): array => [],
            'label' => false,
        ]);
    }

    /**
     * Sylius has no installation record besides the Alma PaymentMethod itself:
     * only its creation form stands for a new installation. A persisted config
     * missing the key was saved before the setting existed and stays off-site.
     * @param FormInterface<mixed> $form
     */
    private function isCreationForm(FormInterface $form): bool
    {
        $gatewayConfig = $form->getParent()?->getData();

        return $gatewayConfig instanceof GatewayConfigInterface && $gatewayConfig->getId() === null;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeConfig(mixed $data): array
    {
        return \is_array($data) ? $data : [];
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $previousConfig
     */
    private function hadNoValidKeyBefore(array $previousConfig): bool
    {
        return $this->nonEmptyString($previousConfig['api_key_live'] ?? null) === null
            && $this->nonEmptyString($previousConfig['api_key_test'] ?? null) === null;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array<string, mixed>>
     */
    private function refreshFeePlans(array $config): array
    {
        return $this->fetchFeePlans($config) ?? $this->fallbackFeePlans($config);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function fetchFeePlans(array $config): ?array
    {
        $key = $this->activeModeKey($config);
        if ($key === null) {
            return null;
        }

        try {
            return $this->feePlansFetcher->fetch($key, $this->activeMode($config));
        } catch (FeePlansFetchFailedException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array<string, mixed>>
     */
    private function fallbackFeePlans(array $config): array
    {
        if ($this->activeModeKey($config) === null) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $persisted */
        $persisted = \is_array($config['fee_plans'] ?? null) ? $config['fee_plans'] : [];

        return $persisted;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function activeMode(array $config): string
    {
        return \in_array($config['api_mode'] ?? null, AlmaConfiguration::MODES, true)
            ? (string) $config['api_mode']
            : AlmaConfiguration::MODE_TEST;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function activeModeKey(array $config): ?string
    {
        return $this->activeMode($config) === AlmaConfiguration::MODE_LIVE
            ? $this->nonEmptyString($config['api_key_live'] ?? null)
            : $this->nonEmptyString($config['api_key_test'] ?? null);
    }

    /**
     * @param FormInterface<mixed> $form
     * @param array<string, array<string, mixed>> $feePlans
     */
    private function persistFeePlans(FormInterface $form, array $feePlans): void
    {
        $gatewayConfig = $form->getParent()?->getData();
        if (!$gatewayConfig instanceof GatewayConfigInterface || $gatewayConfig->getId() === null) {
            return;
        }

        $stored = $gatewayConfig->getConfig();
        if (($stored['fee_plans'] ?? null) === $feePlans) {
            return;
        }

        $stored['fee_plans'] = $feePlans;
        $gatewayConfig->setConfig($stored);
        $this->entityManager->flush();
    }

    /**
     * @param FormInterface<mixed> $form
     * @param array<string, array<string, mixed>> $feePlans
     * @param array<string, array<string, mixed>> $overrides
     */
    private function addFeePlanOverrideFields(FormInterface $form, array $feePlans, array $overrides): void
    {
        foreach ($feePlans as $planKey => $apiPlan) {
            if (($apiPlan['allowed'] ?? false) !== true) {
                continue;
            }

            $override = $overrides[$planKey] ?? [];
            $apiMin = (int) ($apiPlan['min_purchase_amount'] ?? 0);
            $apiMax = (int) ($apiPlan['max_purchase_amount'] ?? 0);

            $form->add('fee_plan_enabled__' . $planKey, CheckboxType::class, [
                'mapped' => false,
                'required' => false,
                'data' => (bool) ($override['enabled'] ?? false),
                'label' => false,
            ]);
            $form->add('fee_plan_override_min__' . $planKey, IntegerType::class, [
                'mapped' => false,
                'required' => false,
                'data' => $override['override_min_purchase_amount'] ?? null,
                'attr' => ['min' => $apiMin, 'max' => $apiMax],
                'label' => false,
            ]);
            $form->add('fee_plan_override_max__' . $planKey, IntegerType::class, [
                'mapped' => false,
                'required' => false,
                'data' => $override['override_max_purchase_amount'] ?? null,
                'attr' => ['min' => $apiMin, 'max' => $apiMax],
                'label' => false,
            ]);
        }
    }

    /**
     * @param FormInterface<mixed> $form
     * @param array<string, array<string, array<string, mixed>>> $displayTexts
     */
    private function addDisplayTextFields(FormInterface $form, array $displayTexts): void
    {
        foreach ($this->localeProvider->getAvailableLocalesCodes() as $locale) {
            foreach ($this->displaySlots() as $slot) {
                $text = $slot === GroupDisplayTextsResolver::UNIFIED_PAYMENT_BUTTON
                    ? $this->displayTextsResolver->resolveUnifiedPaymentButton($displayTexts, $locale)
                    : $this->displayTextsResolver->resolve($displayTexts, PlanGroup::from($slot), $locale);

                $form->add(sprintf('display_title__%s__%s', $slot, $locale), TextType::class, [
                    'mapped' => false,
                    'required' => true,
                    'data' => $text->title,
                    'label' => false,
                    'constraints' => [
                        new NotBlank(message: 'alma_sylius.form.error.display_title_required', groups: ['Default', 'sylius']),
                        new Length(max: self::DISPLAY_TITLE_MAX_LENGTH, groups: ['Default', 'sylius']),
                    ],
                    'attr' => ['maxlength' => self::DISPLAY_TITLE_MAX_LENGTH],
                ]);
                $form->add(sprintf('display_description__%s__%s', $slot, $locale), TextType::class, [
                    'mapped' => false,
                    'required' => false,
                    'data' => $text->description,
                    'label' => false,
                    'constraints' => [
                        new Length(max: self::DISPLAY_DESCRIPTION_MAX_LENGTH, groups: ['Default', 'sylius']),
                    ],
                    'attr' => [
                        'maxlength' => self::DISPLAY_DESCRIPTION_MAX_LENGTH,
                        'placeholder' => 'alma_sylius.form.configuration.display.description_placeholder',
                    ],
                ]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function displaySlots(): array
    {
        return [
            ...array_map(static fn (PlanGroup $group): string => $group->value, PlanGroup::cases()),
            GroupDisplayTextsResolver::UNIFIED_PAYMENT_BUTTON,
        ];
    }

    /**
     * @param FormInterface<mixed> $form
     * @return array<string, array<string, array{title: string, description: string|null}>>
     */
    private function collectDisplayTexts(FormInterface $form): array
    {
        $texts = [];

        foreach ($this->localeProvider->getAvailableLocalesCodes() as $locale) {
            foreach ($this->displaySlots() as $slot) {
                $titleField = sprintf('display_title__%s__%s', $slot, $locale);
                if (!$form->has($titleField)) {
                    continue;
                }

                $description = trim((string) $form->get(sprintf('display_description__%s__%s', $slot, $locale))->getData());

                $texts[$locale][$slot] = [
                    'title' => trim((string) $form->get($titleField)->getData()),
                    'description' => $description === '' ? null : $description,
                ];
            }
        }

        return $texts;
    }

    /**
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $exclusionMessages
     */
    private function addExclusionMessageFields(FormInterface $form, array $exclusionMessages): void
    {
        foreach ($this->localeProvider->getAvailableLocalesCodes() as $locale) {
            $form->add('exclusion_message__' . $locale, TextType::class, [
                'mapped' => false,
                'required' => true,
                'data' => $this->exclusionMessageResolver->resolve($exclusionMessages, $locale),
                'label' => false,
                // The PaymentMethod admin form validates the `sylius` group only.
                'constraints' => [
                    new NotBlank(message: 'alma_sylius.form.error.exclusion_message_required', groups: ['Default', 'sylius']),
                    new Length(max: self::EXCLUSION_MESSAGE_MAX_LENGTH, maxMessage: 'alma_sylius.form.error.exclusion_message_too_long', groups: ['Default', 'sylius']),
                ],
                'attr' => ['maxlength' => self::EXCLUSION_MESSAGE_MAX_LENGTH],
            ]);
        }
    }

    /**
     * @param FormInterface<mixed> $form
     * @return array<string, string>
     */
    private function collectExclusionMessages(FormInterface $form): array
    {
        $messages = [];

        foreach ($this->localeProvider->getAvailableLocalesCodes() as $locale) {
            $field = 'exclusion_message__' . $locale;
            if ($form->has($field)) {
                $messages[$locale] = trim((string) $form->get($field)->getData());
            }
        }

        return $messages;
    }

    private function messageForError(?ApiKeyValidationError $error): string
    {
        return $error === ApiKeyValidationError::CannotCreatePayments
            ? 'alma_sylius.form.error.merchant_cannot_create_payments'
            : 'alma_sylius.form.error.api_key_invalid';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $previous
     */
    private function resolveMerchantId(
        array $data,
        array $previous,
        ?ApiKeyValidationResult $liveResult,
        ?ApiKeyValidationResult $testResult,
    ): ?string {
        $live = $this->nonEmptyString($data['api_key_live'] ?? null);
        $test = $this->nonEmptyString($data['api_key_test'] ?? null);

        if ($live === null && $test === null) {
            return null;
        }

        $mode = $data['api_mode'] ?? AlmaConfiguration::MODE_TEST;
        $activeResult = $mode === AlmaConfiguration::MODE_LIVE ? $liveResult : $testResult;
        $otherResult = $mode === AlmaConfiguration::MODE_LIVE ? $testResult : $liveResult;

        if ($activeResult !== null && $activeResult->isSuccess()) {
            return $activeResult->getMerchantId();
        }

        if ($otherResult !== null && $otherResult->isSuccess()) {
            return $otherResult->getMerchantId();
        }

        return $this->nonEmptyString($previous['merchant_id'] ?? null);
    }

    /**
     * A plan without a row (not allowed by Alma) keeps its persisted entry:
     * the plugin never changes the merchant's enabled flag on its own.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, array<string, mixed>> $feePlans
     * @param array<string, array<string, mixed>> $previousOverrides
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    private function collectOverrides(FormInterface $form, array $feePlans, array $previousOverrides): array
    {
        $overrides = [];
        $warnings = [];

        foreach ($feePlans as $planKey => $apiPlan) {
            $enabledField = 'fee_plan_enabled__' . $planKey;
            $minField = 'fee_plan_override_min__' . $planKey;
            $maxField = 'fee_plan_override_max__' . $planKey;

            if (!$form->has($enabledField)) {
                if (isset($previousOverrides[$planKey])) {
                    $overrides[$planKey] = $previousOverrides[$planKey];
                }
                continue;
            }

            $apiMin = (int) ($apiPlan['min_purchase_amount'] ?? 0);
            $apiMax = (int) ($apiPlan['max_purchase_amount'] ?? 0);

            $enabled = (bool) $form->get($enabledField)->getData();
            [$minClamped, $minWarning] = $this->clampOverride($form->get($minField)->getData(), $apiMin, $apiMax, $planKey);
            [$maxClamped, $maxWarning] = $this->clampOverride($form->get($maxField)->getData(), $apiMin, $apiMax, $planKey);

            if ($minWarning !== null) {
                $warnings[] = $minWarning;
            }
            if ($maxWarning !== null) {
                $warnings[] = $maxWarning;
            }

            if ($enabled === false && $minClamped === null && $maxClamped === null) {
                continue;
            }

            $overrides[$planKey] = [
                'enabled' => $enabled,
                'override_min_purchase_amount' => $minClamped,
                'override_max_purchase_amount' => $maxClamped,
            ];
        }

        return [$overrides, $warnings];
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private function clampOverride(mixed $value, int $apiMin, int $apiMax, string $planKey): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }

        $intValue = (int) $value;
        $clamped = max($apiMin, min($apiMax, $intValue));
        if ($clamped === $intValue) {
            return [$clamped, null];
        }

        $message = $this->translator->trans('alma_sylius.fee_plan.warning.range_clamped', [
            '%plan%' => $planKey,
            '%value%' => $clamped,
        ]);

        return [$clamped, $message];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function withCartWidgetDefaults(array $config): array
    {
        $config['cart_widget_enabled'] = (bool) ($config['cart_widget_enabled'] ?? true);
        if (!\in_array($config['cart_widget_position'] ?? null, CartWidgetPosition::ALL, true)) {
            $config['cart_widget_position'] = CartWidgetPosition::DEFAULT;
        }
        $config['cart_widget_monochrome'] = (bool) ($config['cart_widget_monochrome'] ?? true);
        $config['cart_widget_hide_border'] = (bool) ($config['cart_widget_hide_border'] ?? false);
        if (!\is_int($config['cart_widget_transition_delay'] ?? null)) {
            $config['cart_widget_transition_delay'] = AlmaConfiguration::DEFAULT_CART_WIDGET_TRANSITION_DELAY;
        }
        $config['cart_widget_show_if_not_eligible'] = (bool) ($config['cart_widget_show_if_not_eligible'] ?? true);

        return $config;
    }
}
