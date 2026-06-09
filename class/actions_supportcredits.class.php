<?php
/**
 * Hook handler SupportCredits — v1.5.0
 *
 * ARCHITECTURE HOOKS :
 *
 * Les pages /public/ticket/ de Dolibarr (index.php, list.php, view.php, create.php)
 * N'ONT PAS de hookmanager initialisé (ou pas d'executeHooks() appelé).
 * → Impossible d'injecter du HTML dans ces pages via des hooks Dolibarr standard.
 * → Solution back-office : hooks thirdpartycard, ticketcard, formCreateTicket
 * → Solution portail public : page autonome /public/supportcredits/balance.php
 *
 * HOOKS OPÉRATIONNELS :
 *   thirdpartycard + globalcard    → Bloc carnets sur fiche tiers (liste + détail)
 *   ticketcard + globalcard        → Bloc carnets + alerte solde sur fiche ticket
 *   formCreateTicket               → Alerte solde lors de la création de ticket
 *   formObjectOptions (ticketcard) → Options supplémentaires formulaire ticket
 *
 * @package SupportCredits
 * @author  inno³
 */

dol_include_once('/supportcredits/class/supportcarnet.class.php');
dol_include_once('/supportcredits/lib/supportcredits.lib.php');

class ActionsSupportcredits
{
    /** @var DoliDB */
    public $db;
    /** @var string */
    public $error = '';
    /** @var array */
    public $errors = array();
    /** @var string Contenu HTML à injecter */
    public $resprints = '';

    public function __construct($db)
    {
        $this->db = $db;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : doActions
    // Traite la qualification depuis le panneau injecté sur la fiche ticket
    // native (ticket/card.php). Action : sc_qualify_inline.
    // Chemin d'écriture partagé avec tab_ticket.php via sc_qualify_from_post().
    // ════════════════════════════════════════════════════════════════════════

    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';
        if (strpos($ctx, 'ticketcard') === false) return 0;
        if ($action !== 'sc_qualify_inline') return 0;

        if (!$user->hasRight('supportcredits', 'write')) {
            setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
            return 0;
        }
        if (GETPOST('token', 'alpha') !== newToken() && GETPOST('token', 'alpha') !== $_SESSION['token']) {
            setEventMessages('Jeton de sécurité invalide.', null, 'errors');
            return 0;
        }
        if (!is_object($object) || empty($object->id)) return 0;

        // Re-qualification : on remplace le débit existant. La restitution des
        // crédits + le nouveau débit sont enveloppés dans UNE transaction → si
        // le nouveau débit échoue (solde insuffisant, etc.), tout est annulé et
        // l'ancien rattachement est intégralement préservé.
        $requalify = (int) GETPOST('requalify', 'int');
        if ($requalify) {
            $this->db->begin();
            $deleted = sc_restore_and_delete_consumptions($this->db, (int)$object->id);
            if ($deleted < 0) {
                $this->db->rollback();
                setEventMessages('Erreur lors de la restitution des crédits. Aucune modification effectuée.', null, 'errors');
                $url = DOL_URL_ROOT.'/ticket/card.php?id='.(int)$object->id;
                header('Location: '.$url);
                exit;
            }
            $outcome = sc_qualify_from_post($this->db, $object, $user);
            if ($outcome['level'] === 'errors') {
                $this->db->rollback();
            } else {
                $this->db->commit();
            }
            setEventMessages($outcome['msg'], null, $outcome['level']);
        } else {
            $outcome = sc_qualify_from_post($this->db, $object, $user);
            setEventMessages($outcome['msg'], null, $outcome['level']);
        }

        $url = DOL_URL_ROOT.'/ticket/card.php?id='.(int)$object->id;
        header('Location: '.$url);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : formObjectOptions
    // Appelé dans ticket/card.php et thirdparty/card.php pour injecter du HTML
    // dans les formulaires.
    // Signature officielle Dolibarr.
    // ════════════════════════════════════════════════════════════════════════

    public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';

        // Sur la fiche ticket (création ou édition) → afficher solde client
        if (strpos($ctx, 'ticketcard') !== false) {
            $fk_soc = is_object($object) ? (int)($object->fk_soc ?? 0) : 0;
            if (!$fk_soc) $fk_soc = (int)GETPOST('fk_soc', 'int');

            if ($fk_soc > 0 && in_array($action, array('create', 'edit', ''))) {
                $html = $this->buildInlineBalance($fk_soc);
                if ($html) $this->resprints .= $html;
            }
        }

        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : printCommonFooter
    // ticket/card.php n'exécute AUCUN hook à l'intérieur de showForm() (le
    // formulaire de création) : ni formObjectOptions ni formCreateTicket n'y
    // sont appelés. Le seul point d'injection fiable est printCommonFooter
    // (exécuté dans le footer de chaque page). On y injecte, en JS, une ligne
    // « évaluation libre » juste après la ligne Sévérité. Le champ
    // sc_override_cost est posté avec le formulaire et lu par le trigger
    // TICKET_CREATE, où il remplace le barème de sévérité.
    // ════════════════════════════════════════════════════════════════════════

    public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;
        if (empty($user->hasRight('supportcredits', 'write'))) return 0;
        if (strpos($_SERVER['PHP_SELF'] ?? '', '/ticket/card.php') === false) return 0;

        // Formulaire de création seulement (create = 1er affichage, add = ré-affichage post-erreur)
        $act = GETPOST('action', 'aZ09');
        if ($act !== 'create' && $act !== 'add') return 0;

        $jsLabel = dol_escape_js('Crédit support — évaluation libre');
        $jsUnit  = dol_escape_js('ticket(s)');
        $jsHint  = dol_escape_js(
            'La sévérité ci-dessus débite le carnet à la création du ticket '
            . '(Simple = 1, Moyen = 3, Complexe = 5 ticket·s). '
            . 'Renseignez ce champ pour fixer un nombre exact — il remplace la sévérité.'
        );

        print <<<HTML
<script>
(function () {
    function inject() {
        var f = document.getElementById('form_create_ticket');
        if (!f || document.getElementById('sc-override-row')) return;
        var sev = f.querySelector('#selectseverity_code, select[name="severity_code"]');
        if (!sev) return;
        var sevTr = sev.closest('tr');
        if (!sevTr || !sevTr.parentNode) return;
        var tr = document.createElement('tr');
        tr.id = 'sc-override-row';
        tr.innerHTML =
            '<td><label for="sc_override_cost">{$jsLabel}</label></td>' +
            '<td><input type="number" id="sc_override_cost" name="sc_override_cost" min="1" step="1" class="maxwidth75" placeholder="—"> {$jsUnit}' +
            '<br><span class="opacitymedium" style="font-size:0.85em">{$jsHint}</span></td>';
        sevTr.parentNode.insertBefore(tr, sevTr.nextSibling);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', inject);
    } else {
        inject();
    }
})();
</script>
HTML;
        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : formCreateTicket
    // Appelé spécifiquement lors de la création d'un ticket (back-office ET portail).
    // ════════════════════════════════════════════════════════════════════════

    public function formCreateTicket($parameters, &$object, &$action, $hookmanager)
    {
        global $conf;
        if (empty($conf->supportcredits->enabled)) return 0;

        // Résoudre fk_soc depuis l'objet ou le GET
        $fk_soc = 0;
        if (is_object($object) && !empty($object->fk_soc)) {
            $fk_soc = (int)$object->fk_soc;
        }
        if (!$fk_soc) $fk_soc = (int)GETPOST('fk_soc', 'int');
        if (!$fk_soc) $fk_soc = (int)GETPOST('socid', 'int');

        if ($fk_soc > 0) {
            $html = $this->buildInlineBalance($fk_soc);
            if ($html) $this->resprints .= $html;
        } else {
            // Pas de client identifié → bannière générique
            $this->resprints .= $this->buildSelectSocBalanceJs();
        }

        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : printObjectContent (back-office, après le contenu d'un objet)
    // ════════════════════════════════════════════════════════════════════════

    public function printObjectContent($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;
        if (empty($user->hasRight('supportcredits', 'read'))) return 0;

        $ctx = $parameters['currentcontext'] ?? '';

        // Sur la fiche tiers → bloc carnets détaillé
        if (strpos($ctx, 'thirdpartycard') !== false) {
            $fk_soc = is_object($object) ? (int)($object->id ?? 0) : 0;
            if ($fk_soc > 0) {
                $html = $this->buildDetailedBlock($fk_soc);
                if ($html) $this->resprints .= $html;
            }
        }

        // Sur la fiche commande → liste des carnets générés par cette commande
        if (strpos($ctx, 'ordercard') !== false) {
            $fk_commande = is_object($object) ? (int)($object->id ?? 0) : 0;
            if ($fk_commande > 0) {
                $html = $this->buildOrderCarnetsBlock($fk_commande);
                if ($html) $this->resprints .= $html;
            }
        }

        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : printObjectBankList / printObjectLine
    // Non utilisé — placeholder pour future extension
    // ════════════════════════════════════════════════════════════════════════

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : addMoreActionsButtons
    // Ajoute un bouton "Solde carnets" sur la fiche ticket
    // ════════════════════════════════════════════════════════════════════════

    public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';
        if (strpos($ctx, 'ticketcard') === false) return 0;
        if (!is_object($object) || empty($object->fk_soc)) return 0;

        $fk_soc = (int)$object->fk_soc;
        $total  = $this->getTotalRemaining($fk_soc);
        if ($total < 0) return 0; // pas de carnet actif → rien

        // IMPORTANT : ticket/card.php n'imprime PAS $hookmanager->resPrint pour
        // addMoreActionsButtons. On doit donc print() directement ici (on est déjà
        // dans le flux de sortie, à l'intérieur de <div class="tabsAction">).

        // Bouton « voir les carnets »
        $clr = $total > 5 ? '#27ae60' : ($total > 0 ? '#e67e22' : '#e74c3c');
        $url = dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid=' . $fk_soc;
        print '<a href="' . $url . '" class="butAction" style="background:' . $clr . ';color:#fff" title="Voir les carnets de support">'
            . '<span class="fas fa-ticket-alt pictofixedwidth"></span> ' . $total . ' ticket(s)</a>';

        // Qualification — agents internes avec droit write
        if (empty($user->socid) && $user->hasRight('supportcredits', 'write')) {
            $already = $this->getTicketConsumed((int)$object->id);
            if ($already > 0) {
                // Déjà qualifié : bouton cliquable → panneau pré-rempli pour
                // MODIFIER la qualification (remplace le débit existant de façon
                // atomique). On peut toujours rééquilibrer même si le solde des
                // autres carnets est nul, puisqu'on restitue d'abord les crédits.
                print '<span class="butAction" data-sc-qualify-toggle="1" style="background:#27ae60;color:#fff;cursor:pointer" '
                    . 'title="Ticket qualifié — cliquer pour modifier le débit">'
                    . '<span class="fas fa-check pictofixedwidth"></span> Qualifié (' . $already . ' tk) — modifier</span>';
                print $this->buildQualifyPanel((int)$object->id, $fk_soc, $object, $total, $already);
            } elseif ($total > 0) {
                print '<span class="butAction" data-sc-qualify-toggle="1" style="cursor:pointer" '
                    . 'title="Qualifier ce ticket et débiter un carnet">'
                    . '<span class="fas fa-clipboard-check pictofixedwidth"></span> Qualifier (carnet)</span>';
                print $this->buildQualifyPanel((int)$object->id, $fk_soc, $object, $total);
            }
        }

        return 0; // on garde les boutons natifs
    }

    /**
     * Construit le panneau modal de qualification injecté sur la fiche ticket native.
     * Formulaire POST → ticket/card.php?action=sc_qualify_inline (traité par doActions()).
     */
    private function buildQualifyPanel(int $ticket_id, int $fk_soc, $object, int $total, int $already = 0): string
    {
        $is_requalify = ($already > 0);

        // En re-qualification, le solde mobilisable inclut les crédits qui
        // seront restitués (on supprime le débit existant avant de re-débiter).
        $max_cost = $is_requalify ? ($total + $already) : $total;

        // En re-qualification, on autorise même sans autre carnet disponible
        // (on restitue d'abord). Sinon, il faut au moins un carnet actif.
        $carnets = $this->getCarnetsActifs($fk_soc);
        if (empty($carnets) && !$is_requalify) return '';

        if ($is_requalify) {
            // Pré-sélection sur le coût actuel : 1→simple, 3→moyen, 5→complexe, sinon libre.
            $map = array(1 => 'simple', 3 => 'medium', 5 => 'complex');
            $preset = $map[$already] ?? 'custom';
        } else {
            // Pré-sélection de complexité depuis la sévérité du ticket
            $sev = is_object($object) ? strtoupper((string)($object->severity_code ?? '')) : '';
            $preset = 'simple';
            if (in_array($sev, array('HIGH', 'BLOCKING'), true)) {
                $preset = 'complex';
            } elseif ($sev === 'NORMAL') {
                $preset = 'medium';
            }
        }

        $action_url = DOL_URL_ROOT.'/ticket/card.php?id='.$ticket_id;
        $token      = newToken();

        $opts = array(
            'simple'  => array('Simple', '1 ticket'),
            'medium'  => array('Moyen', '3 tickets'),
            'complex' => array('Complexe', '5 tickets'),
            'custom'  => array('Évaluation libre', 'nb au choix'),
        );

        $h  = '<div id="sc-qualify-overlay" data-sc-qualify-overlay="1" style="display:none;position:fixed;inset:0;z-index:9000;'
            . 'background:rgba(0,0,0,.45);align-items:flex-start;justify-content:center;text-align:left">';
        $h .= '<form method="POST" action="' . dol_escape_htmltag($action_url) . '" '
            . 'style="background:#fff;border-radius:8px;max-width:440px;width:92%;margin-top:9vh;'
            . 'padding:22px 26px;box-shadow:0 10px 40px rgba(0,0,0,.3)">';
        $h .= '<input type="hidden" name="token" value="' . $token . '">';
        $h .= '<input type="hidden" name="action" value="sc_qualify_inline">';
        $h .= '<input type="hidden" name="id" value="' . $ticket_id . '">';
        if ($is_requalify) {
            $h .= '<input type="hidden" name="requalify" value="1">';
        }

        $title = $is_requalify ? 'Modifier la qualification' : 'Qualifier ce ticket';
        $h .= '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">';
        $h .= '<strong style="font-size:1.05em"><span class="fas fa-clipboard-check pictofixedwidth"></span> ' . $title . '</strong>';
        $h .= '<span data-sc-qualify-close="1" style="cursor:pointer;color:#888;font-size:1.4em;line-height:1" title="Fermer">&times;</span>';
        $h .= '</div>';
        if ($is_requalify) {
            $h .= '<div style="color:#888;font-size:.85em;margin-bottom:16px">Débit actuel : <strong>' . $already
                . ' ticket(s)</strong> — la nouvelle valeur le <strong>remplace</strong> (jusqu\'à ' . $max_cost . ' max).</div>';
        } else {
            $h .= '<div style="color:#888;font-size:.85em;margin-bottom:16px">' . $total . ' ticket(s) disponible(s) sur le(s) carnet(s)</div>';
        }

        $h .= '<div style="display:flex;flex-direction:column;gap:6px;margin-bottom:16px">';
        foreach ($opts as $val => $lab) {
            $checked = ($val === $preset) ? ' checked' : '';
            $h .= '<label class="sc-complexity-row" style="display:flex;align-items:center;gap:10px;cursor:pointer;'
                . 'border:1px solid #e0e0e0;border-radius:6px;padding:9px 12px">';
            $h .= '<input type="radio" name="complexity" value="' . $val . '" class="sc-complexity-radio"' . $checked . '>';
            $h .= '<span style="font-weight:600">' . $lab[0] . '</span>';
            $h .= '<span style="color:#999;font-size:.85em">' . $lab[1] . '</span>';
            if ($val === 'custom') {
                $cust_val = ($preset === 'custom') ? ' value="' . $already . '"' : '';
                $cust_dis = ($preset === 'custom') ? '' : ' disabled';
                $h .= '<input type="number" name="custom_cost" id="sc-custom-cost" min="1" max="' . $max_cost . '"' . $cust_val
                    . ' placeholder="nb"' . $cust_dis . ' style="width:70px;margin-left:auto">';
            }
            $h .= '</label>';
        }
        $h .= '</div>';

        // Choix du carnet : seulement s'il y en a plusieurs (sinon auto, plus fluide)
        if (count($carnets) > 1) {
            $h .= '<div style="margin-bottom:16px">';
            $h .= '<label style="font-size:.85em;color:#555">Carnet à débiter</label>';
            $h .= '<select name="fk_carnet" style="width:100%;margin-top:4px">';
            $h .= '<option value="0">Automatique (celui qui expire en premier)</option>';
            foreach ($carnets as $c) {
                $rem = max(0, (int)$c->remaining);
                $h .= '<option value="' . (int)$c->rowid . '">'
                    . dol_escape_htmltag((string)$c->ref) . ' — ' . $rem . ' restant(s)</option>';
            }
            $h .= '</select></div>';
        } else {
            $h .= '<input type="hidden" name="fk_carnet" value="0">';
        }

        $h .= '<div style="display:flex;justify-content:flex-end;gap:8px">';
        $h .= '<span class="butActionDelete" data-sc-qualify-close="1" style="cursor:pointer">Annuler</span>';
        $h .= '<button type="submit" class="butAction">' . ($is_requalify ? 'Mettre à jour' : 'Valider') . '</button>';
        $h .= '</div>';

        $h .= '</form></div>';

        $js_url = dol_buildpath('/supportcredits/js/supportcredits.js', 1);
        $h .= '<script src="' . $js_url . '"></script>';

        return $h;
    }

    /**
     * Total de tickets déjà débités pour ce ticket (0 = non qualifié).
     */
    private function getTicketConsumed(int $fk_ticket): int
    {
        if ($fk_ticket <= 0) return 0;
        $sql = "SELECT SUM(tickets_cost) AS c FROM " . MAIN_DB_PREFIX . "supportcredits_consumption
                WHERE fk_ticket = " . $fk_ticket;
        $res = sc_query_soft($this->db, $sql, __METHOD__);
        if (!$res) return 0;
        $o = $this->db->fetch_object($res);
        return $o ? (int)$o->c : 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : completeTabsHead
    // Ajoute un onglet "Carnets support" sur la fiche tiers et la fiche ticket
    // ════════════════════════════════════════════════════════════════════════

    public function completeTabsHead($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $langs;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';

        // Onglet sur la fiche tiers : DÉSACTIVÉ
        // On n'ajoute pas d'onglet séparé — le bloc carnets s'affiche directement
        // dans la fiche tiers via printObjectContent (ci-dessous).
        // L'onglet reste accessible via le menu Ticket > Vue par client.

        // Onglet sur la fiche ticket
        if (strpos($ctx, 'ticketcard') !== false) {
            if (!isset($parameters['head'])) return 0;
            $head = &$parameters['head'];

            // Anti-doublon : complete_head_from_modules() rappelle ce hook
            // plusieurs fois sur le MÊME tableau $head. Sans cette garde, l'onglet
            // était ajouté 3×. On sort si notre onglet est déjà présent.
            foreach ($head as $h) {
                if (isset($h[2]) && $h[2] === 'supportcredits') return 0;
            }

            $nb     = count($head);
            $fk_soc = is_object($object) ? (int)($object->fk_soc ?? 0) : 0;

            $badge = '';
            if ($fk_soc > 0) {
                $total = $this->getTotalRemaining($fk_soc);
                $badge = $total >= 0
                    ? '<span class="badge marginleftonlyshort" style="background:' . ($total > 5 ? '#27ae60' : ($total > 0 ? '#e67e22' : '#e74c3c')) . ';color:#fff">' . $total . '</span>'
                    : '';
            }

            $head[$nb][0] = dol_buildpath('/supportcredits/tab_ticket.php', 1).'?id=' . (is_object($object) ? $object->id : 0);
            $head[$nb][1] = '<span class="fas fa-ticket-alt pictofixedwidth"></span> Crédit support' . $badge;
            $head[$nb][2] = 'supportcredits';
        }

        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // CONSTRUCTION DES BLOCS HTML
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Bloc inline compact pour formulaire de création ticket.
     * Affiche le solde du client sélectionné.
     */
    private function buildInlineBalance(int $fk_soc): string
    {
        $total = $this->getTotalRemaining($fk_soc);
        if ($total < 0) return ''; // pas de carnet → pas de bloc (pas de bruit inutile)

        $clr  = $total > 5 ? '#27ae60' : ($total > 0 ? '#e67e22' : '#e74c3c');
        $icon = $total > 5 ? '<span class="fas fa-check-circle" style="color:#27ae60"></span>' : ($total > 0 ? '<span class="fas fa-exclamation-triangle" style="color:#e67e22" title="Solde bas — moins de 5 tickets restants"></span>' : '<span class="fas fa-ban" style="color:#e74c3c" title="Aucun ticket disponible"></span>');
        $msg  = $total > 0
            ? $total . ' ticket(s) de support disponible(s)'
            : 'Aucun ticket de support disponible';

        // Récupérer détail carnets pour le tooltip
        $carnets = $this->getCarnetsActifs($fk_soc);
        $detail  = '';
        foreach ($carnets as $c) {
            $rem    = max(0, (int)$c->remaining);
            $exp    = substr($c->date_end, 0, 10);
            $detail .= $c->ref . ' : ' . $rem . ' ticket(s) – expire ' . $exp . '\n';
        }

        $url_carnets = dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid=' . $fk_soc;

        $h  = '<div id="sc-balance-inline" style="margin:8px 0;padding:10px 14px;background:#f8f9fa;'
            . 'border:1px solid ' . ($total > 0 ? '#c3e6cb' : '#f5c6cb') . ';border-radius:6px;'
            . 'display:flex;align-items:center;justify-content:space-between;gap:12px">';
        $h .= '<span style="font-size:0.9em">' . $icon . ' <strong>Crédit support :</strong> '
            . '<span style="color:' . $clr . ';font-weight:bold">' . $msg . '</span>';
        if ($detail) {
            $h .= ' <span class="fas fa-info-circle" style="color:#888;font-size:0.85em;cursor:help" title="' . htmlspecialchars($detail) . '"></span>';
        }
        $h .= '</span>';
        $h .= '<a href="' . $url_carnets . '" style="font-size:0.82em;color:#666;white-space:nowrap" target="_blank">Voir les carnets →</a>';
        $h .= '</div>';

        return $h;
    }

    /**
     * Javascript pour mise à jour dynamique du solde lors du changement de client.
     * Injecté quand aucun client n'est présélectionné.
     */
    private function buildSelectSocBalanceJs(): string
    {
        $ajax_url = dol_buildpath('/supportcredits/ajax/balance_soc.php', 1);

        $js_url = dol_buildpath('/supportcredits/js/supportcredits.js', 1);
        return <<<HTML
<div id="sc-balance-inline" style="margin:8px 0;padding:10px 14px;background:#f8f9fa;
border:1px solid #dee2e6;border-radius:6px;font-size:0.9em;color:#888;display:none">
<span class="fas fa-ticket-alt pictofixedwidth"></span> <strong>Crédit support :</strong> <span id="sc-balance-value">—</span>
</div>
<div id="sc-balance-ajax-data" data-ajax-url="{$ajax_url}" style="display:none"></div>
<script src="{$js_url}"></script>
HTML;
    }

    /**
     * Bloc détaillé pour l'onglet tiers — liste complète des carnets.
     */
    private function buildDetailedBlock(int $fk_soc): string
    {
        $carnets = $this->getCarnetsActifs($fk_soc);
        if (empty($carnets)) return '';

        $total = 0;
        foreach ($carnets as $c) $total += max(0, (int)$c->remaining);

        $clr = $total > 5 ? '#1a7340' : ($total > 0 ? '#a05a00' : '#a01a1a');
        $bg  = $total > 5 ? '#e8f5e9' : ($total > 0 ? '#fff8e1' : '#ffebee');
        $brd = $total > 5 ? '#a5d6a7' : ($total > 0 ? '#ffe082' : '#ef9a9a');

        $h  = '<div style="background:' . $bg . ';border:1px solid ' . $brd . ';border-radius:8px;'
            . 'padding:16px 20px;margin:16px 0">';
        $h .= '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">';
        $h .= '<strong><span class="fas fa-ticket-alt pictofixedwidth"></span> Carnets de support</strong>';
        $h .= '<span style="font-size:1.4em;font-weight:bold;color:' . $clr . '">' . $total
            . ' <small style="font-size:0.5em;color:#666">tickets restants</small></span>';
        $h .= '</div>';

        $h .= '<table class="noborder centpercent" style="font-size:0.88em">';
        $h .= '<tr class="liste_titre"><th>Référence</th><th class="center">Restants</th>'
            . '<th class="center">Utilisés</th><th>Expire le</th><th class="center">Avancement</th></tr>';

        foreach ($carnets as $c) {
            $rem  = max(0, (int)$c->remaining);
            $pct  = $c->tickets_total > 0 ? round((1 - $rem / $c->tickets_total) * 100) : 0;
            $bclr = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#e74c3c');
            $dl   = (int)$c->days_left;
            $dst  = $dl <= 30 ? 'color:#c0392b;font-weight:bold' : ($dl <= 60 ? 'color:#e67e22' : '');

            $h .= '<tr class="oddeven">';
            $h .= '<td>' . dol_escape_htmltag($c->ref) . '</td>';
            $h .= '<td class="center"><strong>' . $rem . '</strong>/' . (int)$c->tickets_total . '</td>';
            $h .= '<td class="center">' . (int)$c->tickets_used . '</td>';
            $h .= '<td style="' . $dst . '">' . substr($c->date_end, 0, 10);
            if ($dl >= 0 && $dl <= 90) $h .= ' <small>(' . $dl . 'j)</small>';
            $h .= '</td>';
            $h .= '<td style="min-width:120px"><div style="background:#eee;border-radius:3px;height:8px">'
                . '<div style="background:' . $bclr . ';width:' . $pct . '%;height:8px;border-radius:3px"></div>'
                . '</div></td>';
            $h .= '</tr>';
        }
        $h .= '</table>';
        $h .= '<div style="text-align:right;margin-top:8px">';
        $h .= '<a href="' . dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid=' . $fk_soc . '" class="butActionSmall">Gérer les carnets →</a>';
        $h .= '</div>';
        $h .= '</div>';

        return $h;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : printFieldListTitle
    // Injecte un bloc solde EN HAUT de la liste de tickets (ticket/list.php)
    // Affiché uniquement si un seul tiers est en contexte :
    //   - External user ($user->socid) → son propre tiers
    //   - Interne + ?socid= ou ?search_fk_soc= dans l'URL → ce tiers
    // ════════════════════════════════════════════════════════════════════════

    /**
     * printFieldListTitle : injecte un <th> "Qualification" dans l'en-tête de la liste tickets.
     * Ce hook est appelé DANS le <tr> d'en-tête du tableau.
     * La bannière de solde est gérée séparément par moreHtmlBeforeTable().
     */
    public function printFieldListTitle($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';
        if (strpos($ctx, 'ticketlist') === false) return 0;

        // Uniquement pour les agents internes (colonnes back-office)
        if (!empty($user->socid)) return 0;

        $this->resprints .= '<th class="center" style="width:90px;font-weight:600">Qualification</th>';
        return 0;
    }

    /**
     * moreHtmlBeforeTable : injecte la bannière de solde AU-DESSUS du tableau tickets.
     * Ce hook est appelé juste avant le rendu du tableau dans ticket/list.php.
     */
    public function moreHtmlBeforeTable($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';
        if (strpos($ctx, 'ticketlist') === false) return 0;

        $fk_soc = 0;
        if (!empty($user->socid)) {
            $fk_soc = (int)$user->socid;
        } elseif (GETPOST('socid', 'int') > 0) {
            $fk_soc = GETPOST('socid', 'int');
        } elseif (GETPOST('search_fk_soc', 'int') > 0) {
            $fk_soc = GETPOST('search_fk_soc', 'int');
        }
        if ($fk_soc <= 0) return 0;

        $html = $this->buildCompactBalanceBar($fk_soc);
        if ($html) {
            $this->resprints .= $html;
        }
        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // CONSTRUCTION : barre de solde compacte (bannière en haut de liste)
    // ════════════════════════════════════════════════════════════════════════

    private function buildCompactBalanceBar(int $fk_soc): string
    {
        $carnets = $this->getCarnetsActifs($fk_soc);
        if (empty($carnets)) return '';

        $total = 0;
        foreach ($carnets as $c) $total += max(0, (int)$c->remaining);

        $clr = $total > 5 ? '#155724' : ($total > 0 ? '#856404' : '#721c24');
        $bg  = $total > 5 ? '#d4edda' : ($total > 0 ? '#fff3cd' : '#f8d7da');
        $brd = $total > 5 ? '#c3e6cb' : ($total > 0 ? '#ffeeba' : '#f5c6cb');
        $ico = $total > 5 ? '&#x1F7E2;' : ($total > 0 ? '&#x1F7E1;' : '&#x1F534;');

        $h  = '<div style="background:' . $bg . ';border:1px solid ' . $brd . ';border-radius:6px;'
            . 'padding:10px 16px;margin-bottom:14px;'
            . 'display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">';

        $h .= '<div style="display:flex;align-items:center;gap:10px">';
        $h .= '<span>' . $ico . '</span>';
        $h .= '<strong style="color:' . $clr . '">Carnets support</strong>';
        $h .= '<span style="font-size:1.3em;font-weight:bold;color:' . $clr . '">' . $total . '</span>';
        $h .= '<span style="color:' . $clr . ';font-size:.85em;opacity:.85">tickets disponibles</span>';
        $h .= '</div>';

        $h .= '<div style="display:flex;gap:5px;align-items:center;flex-wrap:wrap">';
        foreach ($carnets as $c) {
            $rem = max(0, (int)$c->remaining);
            $dl  = (int)$c->days_left;
            $col = ($rem === 0 || $dl <= 30) ? '#721c24' : ($dl <= 60 ? '#856404' : $clr);
            $h .= '<span style="background:#fff;border:1px solid ' . $brd . ';border-radius:4px;'
                . 'padding:2px 7px;font-size:.82em;color:' . $col . '"'
                . ' title="' . dol_escape_htmltag((string)$c->ref) . '">'
                . dol_escape_htmltag((string)$c->ref) . '&nbsp;: <strong>' . $rem . '</strong>';
            if ($dl >= 0 && $dl <= 60) {
                $h .= ' <em style="font-size:.9em">(' . $dl . 'j)</em>';
            }
            $h .= '</span>';
        }
        $url = dol_buildpath('/supportcredits/tab_thirdparty.php', 1).'?socid=' . $fk_soc;
        $h .= '<a href="' . $url . '" class="butActionSmall" '
            . 'style="white-space:nowrap;font-size:.82em">D&eacute;tail &rarr;</a>';
        $h .= '</div>';
        $h .= '</div>';

        return $h;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : printFieldListValue + printFieldListTitle (colonne "Qualification")
    // Affiche un badge "Non qualifié" sur les tickets d'un client avec carnet,
    // quand aucune consommation n'est rattachée à ce ticket.
    // Uniquement pour les agents internes (pas les external users).
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Injecte un en-tête de colonne "Qual." dans la liste des tickets.
     * Le hook printFieldListTitle est appelé en fin de <tr> d'en-tête.
     *
     * Note : printFieldListTitle est DÉJÀ utilisé pour la bannière solde.
     * On complète ici en ajoutant aussi la colonne.
     */
    public function printFieldListValue($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;
        if (empty($conf->supportcredits->enabled)) return 0;

        $ctx = $parameters['currentcontext'] ?? '';
        if (strpos($ctx, 'ticketlist') === false) return 0;

        // Uniquement pour les agents internes
        if (!empty($user->socid)) return 0;

        // Récupérer le ticket courant depuis les paramètres du hook
        $ticket = $parameters['object'] ?? null;
        if (!is_object($ticket) || empty($ticket->rowid)) return 0;

        // Ce ticket a-t-il une consommation SupportCredits ?
        $sql = "SELECT COUNT(*) AS nb
                FROM " . MAIN_DB_PREFIX . "supportcredits_consumption
                WHERE fk_ticket = " . (int)$ticket->rowid;
        $res = sc_query_soft($this->db, $sql, __METHOD__);
        if (!$res) return 0;
        $obj = $this->db->fetch_object($res);

        if ((int)$obj->nb > 0) {
            // Qualifié — badge vert sobre
            $this->resprints .= '<td class="nowraponall center" style="width:90px">'
                . '<span title="Ticket qualifié et rattaché à un carnet" '
                . 'style="color:#27ae60;font-size:.8em">&#x2713; Qualifié</span>'
                . '</td>';
        } else {
            // Non qualifié — badge orange si le client a un carnet actif
            $fk_soc = (int)($ticket->fk_soc ?? 0);
            $has_carnet = false;
            if ($fk_soc > 0) {
                $sql2 = "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "supportcredits_carnet
                         WHERE fk_soc = " . $fk_soc . "
                           AND status = " . SupportCarnet::STATUS_ACTIVE . "
                           AND date_end >= CURDATE()";
                $res2 = sc_query_soft($this->db, $sql2, __METHOD__.'_carnet');
                if ($res2) {
                    $obj2 = $this->db->fetch_object($res2);
                    $has_carnet = ((int)$obj2->nb > 0);
                }
            }

            if ($has_carnet) {
                $qualify_url = dol_buildpath('/supportcredits/tab_ticket.php', 1).'?id=' . (int)$ticket->rowid;
                $this->resprints .= '<td class="nowraponall center" style="width:90px">'
                    . '<a href="' . dol_escape_htmltag($qualify_url) . '" '
                    . 'title="Ce ticket n\'est pas encore qualifié — cliquer pour qualifier" '
                    . 'style="color:#e67e22;font-size:.8em;text-decoration:none">'
                    . '&#x1F3AB; &agrave; qualifier'
                    . '</a>'
                    . '</td>';
            } else {
                // Pas de carnet → cellule vide neutre
                $this->resprints .= '<td></td>';
            }
        }

        return 0;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HOOK : ordercard — Bloc carnets sur la fiche commande
    // Injecte la liste des carnets créés depuis cette commande dans
    // le hook printObjectContent (affiché après les onglets principaux)
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Injecte un bloc "Carnets créés" sur la fiche commande client.
     * Affiche les carnets générés par cette commande (via trigger ORDER_VALIDATE).
     * Ce hook est aussi utilisé par d'autres contextes (thirdpartycard, ticketcard),
     * la méthode printObjectContent existante gère déjà ces cas.
     * On surcharge uniquement pour ordercard.
     */
    private function buildOrderCarnetsBlock(int $fk_commande): string
    {
        global $langs;
        // Récupérer les carnets liés à cette commande

        $sql = "SELECT c.rowid, c.ref, c.tickets_total, c.tickets_used,
                       c.status, c.date_start, c.date_end,
                       (c.tickets_total - c.tickets_used) AS remaining,
                       DATEDIFF(c.date_end, CURDATE()) AS days_left
                FROM " . MAIN_DB_PREFIX . "supportcredits_carnet c
                WHERE c.fk_commande = " . $fk_commande . "
                ORDER BY c.date_start ASC";

        $res = sc_query_soft($this->db, $sql, __METHOD__);
        if (!$res || $this->db->num_rows($res) == 0) return 0;

        $h  = '<div class="div-table-responsive" style="margin-top:20px">';
        $h .= '<div class="tagtable" style="border:1px solid #dee2e6;border-radius:6px;overflow:hidden">';
        $h .= '<div style="background:#f8f9fa;padding:10px 15px;border-bottom:1px solid #dee2e6;'
            . 'display:flex;align-items:center;gap:10px">';
        $h .= '<strong style="color:#2c3e50"><span class="fas fa-ticket-alt pictofixedwidth"></span> Carnets de support créés par cette commande</strong>';
        $h .= '<a href="' . dol_buildpath('/supportcredits/list.php', 1) . '" '
            . 'class="butActionSmall" style="font-size:.82em">Voir tous les carnets</a>';
        $h .= '</div>';
        $h .= '<table class="noborder" style="width:100%">';
        $h .= '<tr class="liste_titre">'
            . '<th>Référence</th>'
            . '<th class="center">Tickets</th>'
            . '<th class="center">Restants</th>'
            . '<th class="center">Statut</th>'
            . '<th>Validité</th>'
            . '<th></th>'
            . '</tr>';

        while ($o = $this->db->fetch_object($res)) {
            $rem   = max(0, (int)$o->remaining);
            $pct   = $o->tickets_total > 0 ? round($o->tickets_used * 100 / $o->tickets_total) : 0;
            $bclr  = $pct < 75 ? '#27ae60' : ($pct < 90 ? '#e67e22' : '#dc3545');
            $dl    = (int)$o->days_left;
            $d_clr = $dl <= 30 ? '#dc3545' : ($dl <= 60 ? '#e67e22' : '#495057');
            $e     = dol_print_date(dol_stringtotime((string)$o->date_end), 'day');

            dol_include_once('/supportcredits/lib/supportcredits.lib.php');
            // If status is Active but expiry date is past, show "Expired" orange badge
            if ((int)$o->status === SupportCarnet::STATUS_ACTIVE && !empty($o->date_end) && $dl <= 0) {
                $badge = '<span style="background:#e67e22;color:white;padding:2px 8px;border-radius:3px;font-size:0.82em">' . $langs->trans('SupportCreditsStatusExpired') . '</span>';
            } else {
                $badge = sc_badge_status((int)$o->status);
            }

            $h .= '<tr class="oddeven">';
            $h .= '<td style="padding:7px 10px">'
                . '<a href="' . dol_buildpath('/supportcredits/card.php', 1).'?id=' . (int)$o->rowid . '">'
                . '<strong>' . dol_escape_htmltag((string)$o->ref) . '</strong>'
                . '</a></td>';
            $h .= '<td style="padding:7px 10px;text-align:center">' . (int)$o->tickets_total . '</td>';
            $h .= '<td style="padding:7px 10px;text-align:center">';
            $h .= '<strong style="color:' . ($rem > 0 ? '#27ae60' : '#dc3545') . '">' . $rem . '</strong>';
            $h .= '<div style="background:#eee;border-radius:3px;height:5px;margin-top:3px">'
                . '<div style="background:' . $bclr . ';width:' . $pct . '%;height:5px;border-radius:3px"></div>'
                . '</div></td>';
            $h .= '<td style="padding:7px 10px;text-align:center">' . $badge . '</td>';
            $h .= '<td style="padding:7px 10px;color:' . $d_clr . '">' . $e;
            if ($dl >= 0 && $dl <= 90) $h .= ' <small>(' . $dl . 'j)</small>';
            $h .= '</td>';
            $h .= '<td style="padding:7px 10px;white-space:nowrap">'
                . '<a href="' . dol_buildpath('/supportcredits/consumptions.php', 1).'?id=' . (int)$o->rowid . '" '
                . 'class="butActionSmall">Consommations</a>'
                . '</td>';
            $h .= '</tr>';
        }

        $h .= '</table></div></div>';
        return $h;
    }

    // ════════════════════════════════════════════════════════════════════════
    // HELPERS SQL
    // ════════════════════════════════════════════════════════════════════════

    private function getTotalRemaining(int $fk_soc): int
    {
        if ($fk_soc <= 0) return -1;
        $sql = "SELECT SUM(tickets_total - tickets_used) AS total
                FROM " . MAIN_DB_PREFIX . "supportcredits_carnet
                WHERE fk_soc = " . (int)$fk_soc . "
                  AND status = " . SupportCarnet::STATUS_ACTIVE . "
                  AND date_end >= CURDATE()";
        $res = sc_query_soft($this->db, $sql, __METHOD__);
        if (!$res) return -1;
        $obj = $this->db->fetch_object($res);
        return $obj ? max(0, (int)$obj->total) : -1;
    }

    private function getCarnetsActifs(int $fk_soc): array
    {
        $sql = "SELECT rowid, ref, tickets_total, tickets_used,
                       (tickets_total - tickets_used) AS remaining,
                       date_end,
                       DATEDIFF(date_end, CURDATE()) AS days_left
                FROM " . MAIN_DB_PREFIX . "supportcredits_carnet
                WHERE fk_soc = " . (int)$fk_soc . "
                  AND status = " . SupportCarnet::STATUS_ACTIVE . "
                  AND date_end >= CURDATE()
                ORDER BY date_end ASC";
        $res = sc_query_soft($this->db, $sql, __METHOD__);
        if (!$res) return array();
        $rows = array();
        while ($o = $this->db->fetch_object($res)) $rows[] = $o;
        return $rows;
    }
}
