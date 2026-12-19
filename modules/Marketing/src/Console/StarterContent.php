<?php

declare(strict_types=1);

namespace Modules\Marketing\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\BrokerStory;
use Modules\Marketing\Highlights;
use Modules\Marketing\LegalDefaults;
use Modules\Marketing\Website;

/**
 * Adds RightAlly's starter website pages in English and Spanish (SG1, specs/marketing/01): home, features, pricing,
 * for agents and security are published; the comparison page is left as a draft because facts about other companies
 * must be checked by a person before they go live. Pages that already exist are never touched.
 */
final class StarterContent extends Command
{
    protected $signature = 'marketing:starter {--refresh : Save the latest starter content as a new draft of pages that already exist (HQ reviews and publishes)}
        {--highlights : Add the "New in RightAlly" highlights and the journeys to the live home, For brokers and For agents pages, once (run on each deploy)}';

    protected $description = "Add RightAlly's starter website pages (existing pages are left alone)";

    public function handle(Website $site, TenantContext $tenants): int
    {
        $hq = Tenant::query()->where('type', 'hq')->first();
        $by = $hq !== null ? $tenants->runAs($hq, fn () => User::query()->where('kind', UserKind::HqStaff)->orderBy('id')->first()) : null;
        if (! $by instanceof User) {
            $this->error('Create an HQ staff account first (tenants:bootstrap-hq).');

            return self::FAILURE;
        }
        $added = 0;
        foreach (self::pages() as [$locale, $slug, $title, $description, $blocks, $publish]) {
            $existing = $site->page($locale, $slug);
            if ($existing !== null) {
                if ($this->option('refresh')) { // MK1: a new draft beside what is live; nothing changes until HQ publishes it
                    $site->saveDraft((string) $existing->ulid, $locale, $slug, $title, $description, $blocks, $by);
                    $added++;
                }

                continue;
            }
            $ulid = $site->saveDraft(null, $locale, $slug, $title, $description, $blocks, $by);
            if ($publish) {
                $site->publish($ulid, $by);
            }
            $added++;
        }
        $this->info("{$added} page(s) added.");
        if ($this->option('highlights')) {
            $this->info(self::addHighlights($site, $by).' page(s) given the highlights.');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<array<string, mixed>>, 5: bool}>
     */
    public static function pages(): array
    {
        $startEn = ['type' => 'cta', 'heading' => 'Ready when you are', 'text' => 'Sign up online in a few minutes. Your brokerage is created the moment your first payment goes through.',
            'label' => 'Start now', 'href' => '/start'];
        $startEs = ['type' => 'cta', 'heading' => 'Listo cuando usted lo esté', 'text' => 'Regístrese en línea en pocos minutos. Su correduría se crea en cuanto se procesa el primer pago.',
            'label' => 'Empezar', 'href' => '/start'];

        return array_merge([
            ['en', '', 'RightAlly: run your whole brokerage in one place', 'Website, CRM, deals, e-sign, commissions, accounting and AI help for US brokerages and agents, in one place, on one bill.', [
                ['type' => 'hero', 'heading' => 'Run your whole real estate business in one place', 'text' => 'Your website, CRM, deals and e-sign, commissions, accounting and AI help, on one bill, easy enough for anyone, and set up for you.',
                    'cta_label' => 'Choose a package', 'cta_href' => '/pricing', 'second_label' => 'Free Health Check', 'second_href' => '/health-check'],
                ['type' => 'doors', 'heading' => 'Which one are you?', 'broker_heading' => 'I run a brokerage', 'broker_text' => 'One system for your agents, deals, compliance and money, with nothing to stitch together.', 'broker_href' => '/for-brokers',
                    'agent_heading' => 'I\'m an agent', 'agent_text' => 'Know who to call today, follow up in a tap, and build your own name.', 'agent_href' => '/for-agents'],
                ['type' => 'answer', 'question' => 'What is RightAlly?', 'answer' => 'RightAlly is one system for US real estate brokerages and agents: website and leads, CRM and follow-up, deals and e-signatures, commissions and payouts, accounting, training and AI help. It replaces separate tools with one login and one bill, and RightAlly moves your people, deals and files over for you.'],
                Highlights::block(Highlights::HOME_HEADING),
                ['type' => 'modules', 'heading' => 'Everything in one place', 'audience' => 'brokerage'],
                ['type' => 'savings', 'heading' => 'What do you pay today?', 'text' => 'Add up the separate tools you pay for now and see it next to one RightAlly bill.', 'audience' => 'brokerage'],
                ['type' => 'steps', 'heading' => 'We move you', 'items' => [
                    ['title' => 'Choose a package', 'text' => 'Pay online; your account is ready straight away.'],
                    ['title' => 'Send us your spreadsheets', 'text' => 'Your people, agents and deals, as they are. We set them up for you.'],
                    ['title' => 'Start in days', 'text' => 'Your website goes live with ready-made content, and a checklist shows what is left.'],
                ]],
                ['type' => 'features', 'heading' => 'Easy for everyone', 'items' => [
                    ['title' => 'Today\'s 10', 'text' => 'Who to call today and why, with big Call and Text buttons.'],
                    ['title' => 'Talk instead of type', 'text' => 'A microphone on every page: say what you need.'],
                    ['title' => 'Help on every page', 'text' => 'A 1-minute video, a printable cheat sheet, or ask us to call you back.'],
                    ['title' => 'Practice first', 'text' => 'Try everything on made-up clients before using it with real ones.'],
                ]],
                ['type' => 'features', 'heading' => 'Your data stays yours', 'items' => [
                    ['title' => 'Kept apart', 'text' => 'Each brokerage\'s data is separate, and an agent\'s private contacts stay theirs.'],
                    ['title' => 'Safe sign-in', 'text' => 'Fingerprint or face sign-in (passkeys) and a second step for everyone.'],
                    ['title' => 'Every change recorded', 'text' => 'A tamper-evident record of who did what, which you can export.'],
                    ['title' => 'Never sold', 'text' => 'Your leads and your clients\' details are never sold or shared.'],
                ]],
                ['type' => 'pricing', 'heading' => 'Public prices', 'note' => '', 'audience' => 'brokerage'],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => 'Do I need a demo before signing up?', 'a' => 'No. Prices are public and you can sign up online. We set up your people and deals for you.'],
                    ['q' => 'Can agents use it on their phone?', 'a' => 'Yes. RightAlly works in the phone\'s browser and can be added to the home screen like an app.'],
                    ['q' => 'Is it hard to learn?', 'a' => 'No. There is a simple view with big buttons, a microphone on every page, help on every page and practice clients to try things on.'],
                    ['q' => 'Is it available in Spanish?', 'a' => 'Yes. Menus, the simple view and client pages work in English and Spanish.'],
                ]],
                $startEn,
            ], true],
            ['en', 'for-brokers', 'RightAlly for brokerages: one system, one bill', 'For broker owners: agents, deals, compliance, commissions, accounting and your website in one system, set up for you.', [
                BrokerStory::brokerHero(),
                BrokerStory::brokerJourney(),
                ...BrokerStory::brokerSpotlights(),
                BrokerStory::brokerMore(),
                ['type' => 'answer', 'question' => 'Why do brokerages choose RightAlly?', 'answer' => 'Because it replaces many separate tools with one system, one login and one bill; it is easy for agents of every age; client data is kept safe and apart; and RightAlly moves your people, agents and deals over for you.'],
                ['type' => 'modules', 'heading' => 'And everything else, included', 'audience' => 'brokerage'],
                ['type' => 'savings', 'heading' => 'What do you pay today?', 'text' => 'Add up what your brokerage pays for separate tools now.', 'audience' => 'brokerage'],
                ['type' => 'pricing', 'heading' => 'Brokerage packages', 'note' => 'Need more texts or an extra module later? Add it on its own.', 'audience' => 'brokerage'],
                $startEn,
            ], true],
            ['es', '', 'RightAlly: la plataforma todo en uno para corredurías', 'Sitio web, CRM, operaciones, cumplimiento, comisiones, contabilidad y asistentes de IA para corredurías en EE. UU., en un solo lugar.', [
                ['type' => 'hero', 'heading' => 'Todo lo que su correduría necesita, en un solo lugar', 'text' => 'Sitio web e IDX, CRM y seguimiento de prospectos, operaciones y cumplimiento, comisiones y pagos, contabilidad, reclutamiento y capacitación, con asistentes de IA.',
                    'cta_label' => 'Empezar', 'cta_href' => '/start', 'second_label' => 'Chequeo gratuito', 'second_href' => '/health-check'],
                ['type' => 'answer', 'question' => '¿Qué es RightAlly?', 'answer' => 'RightAlly es una plataforma todo en uno para corredurías de bienes raíces en Estados Unidos. Reemplaza herramientas separadas de sitio web, CRM, operaciones, cumplimiento, comisiones y contabilidad con un solo sistema fácil de aprender, con precios públicos y registro en línea.'],
                ['type' => 'features', 'heading' => 'Lo que incluye', 'items' => [
                    ['title' => 'Crecer', 'text' => 'Su sitio web con búsqueda IDX, captación de prospectos, seguimiento con IA, marketing y una red de referidos.'],
                    ['title' => 'Operar', 'text' => 'Operaciones, documentos y firma electrónica, plazos y reglas estatales, con un coordinador de transacciones con IA.'],
                    ['title' => 'Dinero', 'text' => 'Planes de comisión, topes y participación de ingresos, pagos a agentes, formularios 1099 y contabilidad.'],
                    ['title' => 'Proteger', 'text' => 'Revisiones de vivienda justa, consentimiento para mensajes de texto, registros de auditoría y control de accesos.'],
                ]],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => '¿Necesito una demostración antes de registrarme?', 'a' => 'No. Los precios son públicos y puede registrarse en línea. Un asesor le ayuda a empezar.'],
                    ['q' => '¿Los agentes pueden usarlo en el teléfono?', 'a' => 'Sí. RightAlly funciona en el navegador del teléfono y se puede agregar a la pantalla de inicio como una aplicación.'],
                ]],
                $startEs,
            ], true],
            ['en', 'pricing', 'RightAlly prices: public, monthly or yearly', 'RightAlly prices for brokerages, shown in full. Sign up online, pay monthly or yearly, and cancel any time.', [
                ['type' => 'hero', 'heading' => 'Simple, public prices', 'text' => 'No demo needed to see what it costs. Pay monthly or yearly.', 'cta_label' => '', 'cta_href' => '', 'second_label' => '', 'second_href' => ''],
                ['type' => 'pricing', 'heading' => 'For brokerages', 'note' => ''],
                ['type' => 'seats', 'heading' => 'For agents', 'note' => 'The brokerage chooses whether it pays for its agents or each agent pays for their own seat.'],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => 'Can agents pay for their own plan?', 'a' => 'Yes. The brokerage can pay for everyone, or agents can pay RightAlly for their own plan.'],
                    ['q' => 'What are credits?', 'a' => 'Some AI and messaging features use credits, so you only pay for what you use. Every package includes some.'],
                ]],
                $startEn,
            ], true],
            ['es', 'pricing', 'Precios de RightAlly: públicos, mensuales o anuales', 'Precios de RightAlly para corredurías, completos. Regístrese en línea, pague mensual o anualmente y cancele cuando quiera.', [
                ['type' => 'hero', 'heading' => 'Precios simples y públicos', 'text' => 'No necesita una demostración para saber cuánto cuesta.', 'cta_label' => '', 'cta_href' => '', 'second_label' => '', 'second_href' => ''],
                ['type' => 'pricing', 'heading' => 'Para corredurías', 'note' => ''],
                ['type' => 'seats', 'heading' => 'Para agentes', 'note' => 'La correduría decide si paga por sus agentes o si cada agente paga su propio puesto.'],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => '¿Los agentes pueden pagar su propio plan?', 'a' => 'Sí. La correduría puede pagar por todos, o cada agente puede pagar su propio plan.'],
                ]],
                $startEs,
            ], true],
            ['en', 'compare', 'RightAlly compared with other brokerage platforms', 'How RightAlly compares with other brokerage software on prices, signup, switching and built-in compliance.', [
                ['type' => 'hero', 'heading' => 'How RightAlly compares', 'text' => 'A fair side-by-side view. Check each fact before publishing.', 'cta_label' => '', 'cta_href' => '', 'second_label' => '', 'second_href' => ''],
                ['type' => 'compare', 'heading' => 'At a glance', 'columns' => ['RightAlly', 'Typical brokerage suite'], 'checked_on' => 'To be checked', 'rows' => [
                    ['label' => 'Public prices', 'values' => ['Yes', 'Often after a demo']],
                    ['label' => 'Online signup', 'values' => ['Yes', 'Sales call first']],
                    ['label' => 'Website, CRM, deals and accounting in one', 'values' => ['Yes', 'Often separate tools']],
                ], 'note' => 'Draft: a person must check every fact about other companies, with sources and the date, before this page is published.'],
                $startEn,
            ], false],
            ['en', 'for-agents', 'RightAlly for agents: your business on your phone', 'For agents: contacts, follow-up, deals and commissions on your phone, with AI that drafts and reminds, in English or Spanish.', [
                ['type' => 'hero', 'heading' => 'Your business, on your phone', 'text' => 'See who to call today, follow up in a tap, track your deals and know what you will be paid.', 'cta_label' => 'Start now', 'cta_href' => '/agents',
                    'second_label' => '', 'second_href' => ''],
                Highlights::agentJourney(),
                ...BrokerStory::agentSpotlights(),
                ['type' => 'modules', 'heading' => 'What you get', 'audience' => 'agent'],
                ['type' => 'savings', 'heading' => 'What do you pay today?', 'text' => 'Add up the tools you pay for yourself now.', 'audience' => 'agent'],
                ['type' => 'pricing', 'heading' => 'Plans for agents', 'note' => '', 'audience' => 'agent'],
                ['type' => 'answer', 'question' => 'Can a solo agent use RightAlly?', 'answer' => 'Yes. Solo agents can sign up for their own plan, use the CRM, follow-up, website and deal tools on their phone, and keep their contacts if they move brokerages. Brokerages can also give every agent access as part of their package.'],
                $startEn,
            ], true],
            ['en', 'security', 'RightAlly security and privacy', 'How RightAlly protects brokerage and client data: separate databases, encryption, two-step sign-in, audit trails and consent rules.', [
                ['type' => 'hero', 'heading' => 'Your data stays yours', 'text' => 'Each brokerage\'s data is kept apart, encrypted, and never sold.', 'cta_label' => '', 'cta_href' => '', 'second_label' => '', 'second_href' => ''],
                ['type' => 'features', 'heading' => 'How we protect it', 'items' => [
                    ['title' => 'Safe sign-in', 'text' => 'Fingerprint or face sign-in (passkeys), and a second step for everyone.'],
                    ['title' => 'Every change recorded', 'text' => 'Who did what and when is recorded and can be exported.'],
                    ['title' => 'Support asks first', 'text' => 'Brokerages can require RightAlly support to ask before viewing their account, and see every visit.'],
                    ['title' => 'Texting consent', 'text' => 'Only people who agreed can be texted, between 8am and 9pm their time.'],
                ]],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => 'Can I export all my data?', 'a' => 'Yes. The owner can download everything the brokerage has in RightAlly at any time.'],
                ]],
                $startEn,
            ], true],
        ], self::featurePages($startEn), self::spanishPages($startEs), LegalDefaults::starterPages());
    }

    /**
     * Owner's request (19 Dec 2026): the "New in RightAlly" highlights on the live home and For brokers pages, and the
     * story (journey and feature sections) on For brokers and For agents, after the top. Added once per page: a page
     * that has ever had them (in any version) is left alone, so HQ can remove them for good. A page with an unpublished
     * draft gets them in the draft too, and the draft stays unpublished.
     */
    public static function addHighlights(Website $site, User $by): int
    {
        // page => [blocks to add, the block type they go after (null: right after the top of the page)]
        $add = ['' => [[Highlights::block(Highlights::HOME_HEADING)], 'answer'],
            'for-brokers' => [[BrokerStory::brokerJourney(), ...BrokerStory::brokerSpotlights(), BrokerStory::brokerMore()], null],
            'for-agents' => [[Highlights::agentJourney(), ...BrokerStory::agentSpotlights()], null]];
        $added = 0;
        foreach ($add as $slug => [$new, $after]) {
            $page = $site->page('en', $slug);
            if ($page === null || $page->status !== 'live' || $page->blocks === null) {
                continue;
            }
            // 19 Dec 2026: a page with an unpublished draft gets the story too, in the live page and in the draft, so
            // the draft stays a draft (never published by this) and publishing it later keeps the story.
            $draft = $page->draft_blocks !== null ? ['title' => (string) $page->draft_title, 'description' => (string) $page->draft_description,
                'blocks' => (array) json_decode((string) $page->draft_blocks, true)] : null;
            $blocks = (array) json_decode((string) $page->blocks, true);
            $versions = DB::connection(Connections::control())->table('marketing_page_versions')->where('page_id', $page->id);
            $new = array_values(array_filter($new, fn (array $b): bool => ! str_contains((string) $page->blocks, (string) $b['heading'])
                && ! $versions->clone()->where('blocks', 'like', '%'.$b['heading'].'%')->exists()));
            if ($new === []) {
                continue;
            }
            $blocks = self::withStory($slug, $blocks, $new, $after);
            $ulid = $site->saveDraft((string) $page->ulid, 'en', $slug, (string) $page->title, (string) $page->description, $blocks, $by);
            $site->publish($ulid, $by);
            if ($draft !== null) {
                $site->saveDraft($ulid, 'en', $slug, $draft['title'], $draft['description'], self::withStory($slug, $draft['blocks'], array_values(array_filter($new,
                    fn (array $b): bool => ! str_contains((string) json_encode($draft['blocks']), (string) $b['heading']))), $after), $by);
            }
            $added++;
        }

        return $added;
    }

    /**
     * The page's blocks with the story added after $after (or after the top), and the new For brokers headline while
     * the page still has the starter's.
     *
     * @param  array<int, mixed>  $blocks
     * @param  list<array<string, mixed>>  $new
     * @return list<array<string, mixed>>
     */
    private static function withStory(string $slug, array $blocks, array $new, ?string $after): array
    {
        $blocks = array_values(array_filter($blocks, 'is_array'));
        $types = array_column($blocks, 'type');
        $at = $after !== null ? array_search($after, $types, true) : false;
        $at = $at !== false ? $at + 1 : (($types[0] ?? null) === 'hero' ? 1 : 0);
        array_splice($blocks, $at, 0, $new);
        if ($slug === 'for-brokers' && ($blocks[0]['type'] ?? null) === 'hero' && ($blocks[0]['heading'] ?? null) === BrokerStory::OLD_BROKER_HERO) {
            $blocks[0] = BrokerStory::brokerHero();
        }

        return $blocks;
    }

    /**
     * Owner's request (19 Dec 2026): a page for each feature that gets a broker's attention (Highlights).
     *
     * @param  array<string, mixed>  $startEn
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<array<string, mixed>>, 5: bool}>
     */
    public static function featurePages(array $startEn): array
    {
        $talk = ['cta_label' => 'Choose a package', 'cta_href' => '/pricing', 'second_label' => 'Free Health Check', 'second_href' => '/health-check'];

        return [
            ['en', 'features/recruiting', 'Find agents ready to move: recruiting in RightAlly', 'See every agent in your market with their MLS sales, who is likely to move and why, and recruit them from one board.', [
                ['type' => 'hero', 'heading' => 'Know which agents to call, and when', 'text' => 'Every agent in your market with their last 12 months of sales, a score for how likely they are to move, and one board to recruit them on.'] + $talk,
                ['type' => 'answer', 'question' => 'How does RightAlly help a brokerage recruit agents?', 'answer' => 'RightAlly lists the agents in your market with their sales from the MLS, scores how likely each one is to move and says why, and puts the ones you choose on a recruiting board. You are alerted when an agent you are recruiting changes brokerage or their sales jump, so you call at the right moment.'],
                ['type' => 'steps', 'heading' => 'How it works', 'items' => [
                    ['title' => 'See your market', 'text' => 'The agent database shows each agent outside your brokerage: closed sales in the last 12 months, listing and buyer sides, volume, and how that compares with the year before.'],
                    ['title' => 'Spot who may move', 'text' => 'A "likely to move" score from 0 to 100, with the reasons in plain words: changed brokerage recently, sales up, a team that split, a higher cap where they are now.'],
                    ['title' => 'Press Recruit', 'text' => 'The agent goes on your recruiting board with a first call set for tomorrow. Move them along: to reach, talking, meeting set, offer made.'],
                    ['title' => 'Get the timing right', 'text' => 'Every morning RightAlly checks the MLS again and alerts you when an agent on your board changes brokerage or has a big jump in sales.'],
                ]],
                ['type' => 'features', 'heading' => 'Everything a recruiter needs', 'items' => [
                    ['title' => 'Search and sort', 'text' => 'By name, office or MLS ID, by number of sales, or only agents who changed brokerage recently.'],
                    ['title' => 'Compare your plan', 'text' => 'Show a recruit what they would keep on your commission plan next to their brokerage today.'],
                    ['title' => 'Careers page and your story', 'text' => 'A public "join us" page and your own pitch, so agents who look you up see why they should talk to you.'],
                    ['title' => 'Recruiting campaigns', 'text' => 'Emails to the agents you are recruiting, and results that show who joined from which effort.'],
                ]],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => 'Where does the agent data come from?', 'a' => 'From your MLS, once it allows RightAlly to receive agent production data for your brokerage. The list fills the morning after that is approved.'],
                    ['q' => 'Are my own agents in the list?', 'a' => 'No. Enter your MLS office IDs and your own agents are left out.'],
                    ['q' => 'Is it included in my package?', 'a' => 'The pricing page shows which packages include Recruiting.'],
                ]],
                $startEn,
            ], true],
            ['en', 'features/contract-assistant', 'Contracts written from a conversation: RightAlly', 'Agents answer plain questions and Ally fills in the state contract and addenda. Texas TREC forms built in; brokers approve before signing.', [
                ['type' => 'hero', 'heading' => 'Your agents answer questions. Ally writes the contract.', 'text' => 'Plain questions, typed or spoken, then the state\'s contract and the right addenda filled in, box by box, for the broker to approve.'] + $talk,
                ['type' => 'answer', 'question' => 'What does the RightAlly contract assistant do?', 'answer' => 'On a deal, the agent presses Write the contract and answers plain questions. Ally picks the forms the deal needs, such as the financing addendum or the HOA addendum, fills every box from the answers and the deal, and sends the contract to the broker to approve before the client signs. It never suggests amounts and never writes legal wording.'],
                ['type' => 'features', 'heading' => 'Which states', 'items' => [
                    ['title' => 'Texas', 'text' => 'RightAlly adds the TREC forms for you and keeps them on TREC\'s newest edition. The One to Four Family Residential Contract (Resale), the Third Party Financing Addendum and the Sale of Other Property addendum are filled box by box.'],
                    ['title' => 'Florida', 'text' => 'Upload the Florida Realtors/Florida Bar contracts and riders once (they are licensed to members). Ally fills them for every agent.'],
                    ['title' => 'Illinois', 'text' => 'Upload the Multi-Board Residential Real Estate Contract and the disclosures once; Ally fills them.'],
                    ['title' => 'Mississippi', 'text' => 'Upload the F1 contract and the disclosures once; Ally fills them.'],
                ]],
                ['type' => 'steps', 'heading' => 'From questions to signatures', 'items' => [
                    ['title' => 'Answer questions', 'text' => 'One at a time, in plain words. The price and names are suggested from the deal; nothing about money is ever suggested.'],
                    ['title' => 'Check the contract', 'text' => 'The agent sees every form filled in and can change any answer.'],
                    ['title' => 'Broker approves', 'text' => 'Every contract from the assistant goes to the broker first, who approves it or sends it back with a note.'],
                    ['title' => 'Send for signature', 'text' => 'The client signs and initials online, and the signed contract is kept with the deal.'],
                ]],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => 'Does the AI write legal wording?', 'a' => 'No. It only fills in the official forms from the agent\'s answers. Special provisions are business details the agent gives; the broker reviews everything.'],
                    ['q' => 'What about other states?', 'a' => 'Forms and e-signatures work in every state with your own forms. The contract assistant covers Texas, Florida, Illinois and Mississippi today.'],
                ]],
                $startEn,
            ], true],
            ['en', 'features/ai-assistant', 'Ally, the AI assistant in every RightAlly page', 'Type or speak: Ally finds the page, starts the task and drafts the message. Plus a website that writes articles about your cities.', [
                ['type' => 'hero', 'heading' => 'An assistant on every page. Just say what you need.', 'text' => 'Type or speak, and Ally finds the page, starts the task or drafts the message, for brokers and agents alike.'] + $talk,
                ['type' => 'answer', 'question' => 'What is Ally in RightAlly?', 'answer' => 'Ally is the AI assistant built into every RightAlly page. Brokers and agents type or speak what they need, and Ally opens the right page, starts the task, drafts the message or writes the contract. An agent\'s Ally only sees that agent\'s own work, and one brokerage never sees another\'s data.'],
                Highlights::block('What Ally does for you'),
                ['type' => 'features', 'heading' => 'Safe by design', 'items' => [
                    ['title' => 'Only your own work', 'text' => 'An agent\'s assistant sees that agent\'s clients and deals, not the whole brokerage.'],
                    ['title' => 'Texting rules built in', 'text' => 'Messages only go to people who agreed to be texted, between 8am and 9pm their time.'],
                    ['title' => 'Fair Housing checks', 'text' => 'Ads and articles never describe who should live somewhere.'],
                    ['title' => 'Pay for what you use', 'text' => 'AI features use credits; every package includes some, and you see them before they are used.'],
                ]],
                $startEn,
            ], true],
        ];
    }

    /**
     * SITE3: the Spanish twins of the brokerage, agent and security pages. They use the same addresses as the English
     * pages (/es/for-brokers and /for-brokers), like pricing does, so each pair is linked for search engines (hreflang)
     * and the language selector lands on the same page in the other language.
     *
     * @param  array<string, mixed>  $startEs
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<array<string, mixed>>, 5: bool}>
     */
    private static function spanishPages(array $startEs): array
    {
        return [
            ['es', 'for-brokers', 'RightAlly para corredurías: un sistema, una factura', 'Para dueños de corredurías: agentes, operaciones, cumplimiento, comisiones, contabilidad y su sitio web en un solo sistema.', [
                ['type' => 'hero', 'heading' => 'Un sistema para toda su correduría', 'text' => 'Agentes, operaciones y cumplimiento, comisiones y pagos, contabilidad, reclutamiento y su sitio web, en una sola factura. Nosotros hacemos la mudanza.',
                    'cta_label' => 'Elegir un paquete', 'cta_href' => '/es/pricing', 'second_label' => 'Chequeo gratuito', 'second_href' => '/health-check'],
                ['type' => 'answer', 'question' => '¿Por qué las corredurías eligen RightAlly?', 'answer' => 'Porque reemplaza muchas herramientas separadas con un solo sistema, un solo inicio de sesión y una sola factura; es fácil para agentes de todas las edades; los datos de los clientes se mantienen seguros y separados; y RightAlly traslada a su gente, sus agentes y sus operaciones por usted.'],
                ['type' => 'modules', 'heading' => 'Lo que recibe su correduría', 'audience' => 'brokerage'],
                ['type' => 'savings', 'heading' => '¿Cuánto paga hoy?', 'text' => 'Sume lo que su correduría paga hoy por herramientas separadas.', 'audience' => 'brokerage'],
                ['type' => 'pricing', 'heading' => 'Paquetes para corredurías', 'note' => '¿Necesita más mensajes de texto o un módulo adicional? Agréguelo por separado.', 'audience' => 'brokerage'],
                $startEs,
            ], true],
            ['es', 'for-agents', 'RightAlly para agentes: su negocio en su teléfono', 'Para agentes: contactos, seguimiento, operaciones y comisiones en su teléfono, con IA que redacta y le recuerda.', [
                ['type' => 'hero', 'heading' => 'Su negocio, en su teléfono', 'text' => 'Vea a quién llamar hoy, haga seguimiento con un toque, siga sus operaciones y sepa cuánto le van a pagar.', 'cta_label' => 'Empezar', 'cta_href' => '/agents',
                    'second_label' => '', 'second_href' => ''],
                ['type' => 'modules', 'heading' => 'Lo que recibe', 'audience' => 'agent'],
                ['type' => 'savings', 'heading' => '¿Cuánto paga hoy?', 'text' => 'Sume las herramientas que hoy paga usted mismo.', 'audience' => 'agent'],
                ['type' => 'pricing', 'heading' => 'Planes para agentes', 'note' => '', 'audience' => 'agent'],
                ['type' => 'answer', 'question' => '¿Un agente independiente puede usar RightAlly?', 'answer' => 'Sí. Los agentes independientes pueden registrarse en su propio plan, usar el CRM, el seguimiento, el sitio web y las herramientas de operaciones en su teléfono, y conservar sus contactos si cambian de correduría. Las corredurías también pueden dar acceso a todos sus agentes como parte de su paquete.'],
                $startEs,
            ], true],
            ['es', 'security', 'Seguridad y privacidad en RightAlly', 'Cómo RightAlly protege sus datos: bases de datos separadas, cifrado, inicio de sesión en dos pasos, registros de auditoría y consentimiento.', [
                ['type' => 'hero', 'heading' => 'Sus datos son suyos', 'text' => 'Los datos de cada correduría se mantienen separados, cifrados y nunca se venden.', 'cta_label' => '', 'cta_href' => '', 'second_label' => '', 'second_href' => ''],
                ['type' => 'features', 'heading' => 'Cómo los protegemos', 'items' => [
                    ['title' => 'Inicio de sesión seguro', 'text' => 'Inicio de sesión con huella o rostro (llaves de acceso) y un segundo paso para todos.'],
                    ['title' => 'Registro de auditoría', 'text' => 'Se registra quién hizo qué y cuándo, y se puede exportar.'],
                    ['title' => 'Soporte pide permiso', 'text' => 'Las corredurías pueden exigir que el soporte de RightAlly pida permiso antes de ver su cuenta, y ver cada visita.'],
                    ['title' => 'Consentimiento para textos', 'text' => 'Solo se envían textos a quienes aceptaron, entre las 8 a. m. y las 9 p. m. de su hora local.'],
                ]],
                ['type' => 'faq', 'heading' => '', 'items' => [
                    ['q' => '¿Puedo exportar todos mis datos?', 'a' => 'Sí. El dueño puede descargar en cualquier momento todo lo que la correduría tiene en RightAlly.'],
                ]],
                $startEs,
            ], true],
        ];
    }
}
