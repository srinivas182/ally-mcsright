{{-- CT1: "Talk to us" on RightAlly's own blog posts and landing pages. Each answer is a lead in HQ's CRM, named after this page. --}}
@php
    $es = ($L ?? 'en') === 'es';
    $sent = request()->query('sent') === '1';
    $talkError = \Modules\Sites\Support\FormNotice::read(request(), 'talk_error')['message']; // B143: only our own sealed message
    $hqTenant = \Modules\Core\Tenancy\Models\Tenant::query()->where('type', \Modules\Core\Tenancy\Enums\TenantType::Hq)->value('id');
    $bot = app(\Modules\Core\Security\BotProtection::class)->widget($hqTenant !== null ? (int) $hqTenant : null);
@endphp
<style>
    .talk{background:var(--tint)}.talk .wrap{display:grid;gap:40px;align-items:start}
    @media (min-width:900px){.talk .wrap{grid-template-columns:1fr 1.1fr}}
    .talk h2{font-size:clamp(28px,3vw,38px);letter-spacing:-.02em;margin:0 0 12px}
    .talk .actions{margin-top:18px}
    .talk form{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:28px;box-shadow:var(--shadow);display:grid;gap:14px}
    .talk .two{display:grid;gap:14px}@media (min-width:600px){.talk .two{grid-template-columns:1fr 1fr}}
    .talk label{display:grid;gap:6px;font-weight:600;font-size:15px}
    .talk input,.talk select,.talk textarea{font:inherit;font-weight:400;padding:12px 14px;border:1px solid var(--line);border-radius:12px;background:#fff;color:var(--ink);min-height:50px}
    .talk textarea{min-height:96px}
    .talk .consent{display:flex;gap:10px;align-items:flex-start;font-weight:400;font-size:14px;color:var(--muted)}
    .talk .consent input{min-height:auto;margin-top:4px;width:20px;height:20px;flex:none}
    .talk .trap{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
    .talk .ok{background:#ECFDF3;border:1px solid #ABEFC6;color:#05603A;border-radius:14px;padding:18px 20px;font-weight:600}
    .talk .err{background:#FEF3F2;border:1px solid #FECDCA;color:#B42318;border-radius:12px;padding:12px 14px;margin:0}
    .talk form .btn{width:100%;margin:4px 0 0}
</style>
<section class="talk" id="talk">
    <div class="wrap">
        <div>
            <h2>{{ $es ? 'Vea RightAlly con su propia oficina' : 'See RightAlly with your own brokerage' }}</h2>
            <p class="lead">{{ $es ? 'Cuéntenos un poco sobre su oficina. Le mostramos cómo funcionaría con sus agentes, sus formularios y sus números. Sin presión.' : 'Tell us a little about your brokerage. We will show you how it works with your agents, your forms and your numbers. No pressure.' }}</p>
            <div class="actions">
                <a class="btn" href="{{ $start }}">{{ $es ? 'Empezar ahora' : 'Start now' }}</a>
                <a class="btn ghost" href="{{ $healthCheck }}">{{ $es ? 'Chequeo gratuito' : 'Free Health Check' }}</a>
            </div>
        </div>
        @if ($sent)
            <p class="ok" role="status">{{ $es ? 'Gracias. Le contactaremos en un día hábil.' : 'Thank you. We will be in touch within one business day.' }}</p>
        @else
            <form method="post" action="/talk">
                @if ($talkError)<p class="err" role="alert">{{ $talkError }}</p>@endif
                <div class="two">
                    <label>{{ $es ? 'Su nombre' : 'Your name' }} <input name="name" required autocomplete="name"></label>
                    <label>{{ $es ? 'Oficina' : 'Brokerage' }} <input name="brokerage" autocomplete="organization"></label>
                </div>
                <div class="two">
                    <label>Email <input type="email" name="email" required autocomplete="email"></label>
                    <label>{{ $es ? 'Teléfono móvil' : 'Mobile phone' }} <input type="tel" name="phone" autocomplete="tel"></label>
                </div>
                <label>{{ $es ? 'Agentes' : 'How many agents?' }}
                    <select name="agents"><option value="">{{ $es ? 'Elija…' : 'Choose…' }}</option>@foreach (\Modules\Marketing\Http\TalkController::AGENTS as $v => $label)<option value="{{ $v }}">{{ $label }}</option>@endforeach</select>
                </label>
                <label>{{ $es ? '¿Qué le gustaría ver?' : 'What would you like to see?' }} <textarea name="message" rows="3"></textarea></label>
                <label class="consent"><input type="checkbox" name="sms_consent" value="1"> <span>{{ \Modules\Marketing\Http\TalkController::CONSENT }}</span></label>
                <div class="trap" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
                <input type="hidden" name="return" value="{{ $talkReturn }}"><input type="hidden" name="page" value="{{ $talkPage }}">
                <input type="hidden" name="t" value="{{ \Illuminate\Support\Facades\Crypt::encryptString((string) time()) }}">
                @include('core::bot-check', ['bot' => $bot])
                <button class="btn" type="submit">{{ $es ? 'Hablar con nosotros' : 'Talk to us' }}</button>
            </form>
        @endif
    </div>
</section>
