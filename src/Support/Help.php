<?php

namespace CharlesStOlive\FilamentTma\Support;

use CharlesStOlive\FilamentUi\Actions\DocumentationAction;
use Filament\Actions\Action;
use Throwable;

/**
 * Le « ? » bleu des écrans du module (`DocumentationAction` de filament-ui) : il ouvre une page de l'aide
 * (docs/knowledge-base/tma) dans une fenêtre.
 *
 *     TextInput::make('uid')->hintAction(Help::action('tma.demarrer.identifiant', __('À quoi sert l’identifiant ?')))
 *     Section::make(...)->headerActions([Help::title('tma.demarrer.jetons', __('Les comptes et leurs jetons'))])
 *
 * Une application sans base de connaissances (pas de KnowledgeBaseCompanionPlugin, pages non publiées) n'a simplement
 * pas de « ? » : l'action est cachée, l'écran ne change pas.
 *
 * Dans le panel des clients hébergés, seules les pages qui les concernent s'ouvrent (`CLIENT_PAGES`) : ni la mise en route,
 * ni les droits, ni l'aide des autres modules.
 */
final class Help
{
    /** Les pages d'aide utiles à une personne d'un client hébergé. */
    public const CLIENT_PAGES = [
        'tma.comprendre', 'tma.comprendre.la-main', 'tma.comprendre.vocabulaire', 'tma.glossaire',
        'tma.tickets', 'tma.tickets.annuler', 'tma.tickets.cloture-automatique', 'tma.tickets.en-cours', 'tma.tickets.pause',
        'tma.tickets.prepares', 'tma.tickets.priorite-echeance', 'tma.tickets.question-reponse', 'tma.tickets.soumettre', 'tma.tickets.validation',
        'tma.chronologie', 'tma.chronologie.fichiers', 'tma.chronologie.mise-en-forme', 'tma.chronologie.notes', 'tma.chronologie.orthographe',
        'tma.taches', 'tma.taches.periode', 'tma.taches.questions',
        'tma.projets', 'tma.projets.fourchette', 'tma.temps', 'tma.notifications',
    ];

    /** Cette page peut s'ouvrir pour qui regarde : toutes, sauf dans l'espace d'un client hébergé. */
    public static function isOpen(string $page): bool
    {
        return (Viewpoint::hostedUid() === null && ! HostedPanel::isCurrent()) || in_array($page, self::CLIENT_PAGES, true);
    }

    /**
     * Le menu d'aide d'un écran : ses pages, moins celles qui ne sont pas pour qui regarde.
     *
     * @param  array<int, string>  $pages
     * @return array<int, string>
     */
    public static function menu(array $pages): array
    {
        return array_values(array_filter($pages, self::isOpen(...)));
    }

    /** Le « ? » seul, juste après le libellé ; `$label` en infobulle. */
    public static function action(string $page, string $label): Action
    {
        if (! self::isOpen($page)) {
            return self::none($page);
        }

        try {
            return DocumentationAction::forDocumentable($page)->label($label);
        } catch (Throwable) {
            return self::none($page);
        }
    }

    /** Le « ? » avec son titre en toutes lettres, au bout de la ligne : pour l'en-tête d'une section. */
    public static function title(string $page, string $label): Action
    {
        $action = self::action($page, $label);

        return $action instanceof DocumentationAction ? $action->fullTitle() : $action;
    }

    private static function none(string $page): Action
    {
        return Action::make('tma_help_'.str_replace(['.', '-'], '_', $page))->hidden();
    }
}
