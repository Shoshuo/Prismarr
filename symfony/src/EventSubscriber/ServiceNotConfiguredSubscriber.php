<?php

namespace App\EventSubscriber;

use App\Exception\ServiceNotConfiguredException;
use App\Util\JsonEndpoint;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Turns ServiceNotConfiguredException into a clean error page telling
 * the user to configure the service from the administration area.
 */
class ServiceNotConfiguredSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Environment $twig,
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onException', 0],
        ];
    }

    public function onException(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        while ($throwable !== null && !$throwable instanceof ServiceNotConfiguredException) {
            $throwable = $throwable->getPrevious();
        }
        if (!$throwable instanceof ServiceNotConfiguredException) {
            return;
        }

        // JSON endpoints answer in the controllers' error shape: an HTML page
        // is unparseable for the fetch that called them, and the flash would
        // surface on whatever page the user opens next.
        if (JsonEndpoint::expected($event->getRequest())) {
            $event->setResponse(new JsonResponse([
                'ok'      => false,
                'error'   => $this->translator->trans('error.service_not_configured.service_unavailable_warn', ['service' => $throwable->service]),
                'reason'  => 'service_not_configured',
                'service' => $throwable->service,
            ], Response::HTTP_SERVICE_UNAVAILABLE));
            return;
        }

        $session = $this->requestStack->getSession();
        if (method_exists($session, 'getFlashBag')) {
            $session->getFlashBag()->add(
                'warning',
                $this->translator->trans('error.service_not_configured.service_unavailable_warn', ['service' => $throwable->service]),
            );
        }

        $response = new \Symfony\Component\HttpFoundation\Response(
            $this->twig->render('error/service_not_configured.html.twig', [
                'service' => $throwable->service,
                'key'     => $throwable->missingKey,
            ]),
            \Symfony\Component\HttpFoundation\Response::HTTP_SERVICE_UNAVAILABLE,
        );
        $event->setResponse($response);
    }
}
