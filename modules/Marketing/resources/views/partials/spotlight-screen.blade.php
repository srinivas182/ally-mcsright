{{-- 19 Dec 2026: the picture beside each section, drawn to match what the section says (a call for "called within a
     minute", a phone for an agent's day, a contract page for contracts…). Illustrations with made-up people and
     numbers, not anyone's account. --}}
@php($sc = \Modules\Marketing\BrokerStory::SCREENS[$visual])
<div class="s-visual v-{{ $visual }}" aria-hidden="true">
    @switch($visual)
        @case('leads')
            <div class="s-app v-call">
                <div class="c-head"><span class="c-live">Live call</span><b class="c-timer">0:48</b><small>after the lead asked</small></div>
                <div class="c-who"><i>SR</i><span><b>Sam Reed</b>Asked about 1408 Wren Ln · agreed to calls</span></div>
                <div class="c-wave">@for ($w = 0; $w < 28; $w++)<span style="height:{{ [30, 55, 80, 45, 70, 35, 90, 60, 40, 75][$w % 10] }}%"></span>@endfor</div>
                <p class="c-say">"Saturday at 10 works. I'll text you Maya's details now."</p>
                <ol class="c-line">
                    <li><b>7:52:10 pm</b>Lead fills in your website form</li>
                    <li><b>7:52:58 pm</b>Ally calls Sam</li>
                    <li><b>7:55:20 pm</b>Tour booked for Saturday</li>
                    <li class="now"><b>7:55:21 pm</b>Maya gets the lead and the notes</li>
                </ol>
            </div>
            @break
        @case('join')
        @case('agents')
            <div class="v-phone">
                <div class="p-notch"></div>
                <div class="p-top"><b>{{ $sc['title'] }}</b><span>{{ $sc['sub'] }}</span></div>
                @if ($visual === 'join')
                    <div class="p-form">
                        <label>Name<span>Jordan Ellis</span></label>
                        <label>Texas license<span>0791234 <em class="ok">Active · checked</em></span></label>
                        <label>Your plan<span>80/20 split · $16,000 cap</span></label>
                        <label>Seat<span>Paid by the brokerage</span></label>
                        <p class="p-btn">Join Lone Star Realty</p>
                    </div>
                @else
                    <ul class="p-list">@foreach ($sc['rows'] as [$name, $why])
                        <li><span><b>{{ $name }}</b>{{ $why }}</span><em>Call</em><em class="t">Text</em></li>
                    @endforeach</ul>
                    <p class="p-mic"><i></i>"Remind me to call the Reeds Friday"</p>
                @endif
            </div>
            @break
        @case('contracts')
            <div class="v-doc">
                <div class="d-q"><small>Question 6 of 18</small><b>What is the sales price?</b><span>438,000</span></div>
                <div class="d-page">
                    <p class="d-title">One to Four Family Residential Contract (Resale)</p>
                    <p class="d-line">2. PROPERTY: Lot <u></u> Block <u></u>, City of <mark>Frisco</mark></p>
                    <p class="d-line">known as <mark>1408 Wren Ln, Frisco, TX 75034</mark></p>
                    <p class="d-line">3. SALES PRICE:</p>
                    <p class="d-line in">A. Cash portion <mark>$38,000.00</mark></p>
                    <p class="d-line in">B. Financing (addendum) <i class="tick"></i> <mark>$400,000.00</mark></p>
                    <p class="d-line in">C. Sales Price (A + B) <mark class="new">$438,000.00</mark></p>
                    <p class="d-line">5. EARNEST MONEY: <mark>$4,000.00</mark> · Option fee <mark>$200.00</mark></p>
                    <p class="d-sign"><span>Buyer</span><span>Seller</span></p>
                </div>
            </div>
            @break
        @case('compliance')
            <div class="v-doc v-review">
                <div class="d-page">
                    <p class="d-title">14 Oak Lane · purchase contract · page 4 of 11</p>
                    <p class="d-line"><u class="w"></u></p><p class="d-line"><u class="w2"></u></p><p class="d-line"><u class="w"></u></p>
                    <p class="d-init"><span>Buyer <b class="miss">?</b></span><span>Buyer <b>JR</b></span><span>Seller <b>SS</b></span><span>Seller <b>SS</b></span></p>
                    <span class="d-flag">Buyer's initials missing</span>
                </div>
                <ul class="d-findings">
                    <li class="bad"><b>Initials missing</b>14 Oak Lane, page 4</li>
                    <li class="bad"><b>Disclosure not signed</b>22 Elm St</li>
                    <li><b>License active</b>All 4 agents on these files</li>
                    <li><b>Newest form edition</b>TREC 20-19</li>
                </ul>
            </div>
            @break
        @case('commissions')
            <div class="s-app v-pay">
                <div class="s-top"><b>Closing: 1408 Wren Ln</b><span>Maya Okafor · 80/20 split, $16,000 cap</span></div>
                <div class="y-big"><small>Maya's payout</small><b>$10,117</b><em>Ready to pay</em></div>
                <div class="y-bar"><span class="a" style="width:77%">Maya $10,117</span><span class="b" style="width:20%">Brokerage</span><span class="c" style="width:3%"></span></div>
                <p class="y-key"><span class="a"></span>Agent <span class="b"></span>Brokerage share $2,628 <span class="c"></span>Fee $395</p>
                <div class="y-cap"><small>Cap this year</small><div><span style="width:68%"></span></div><b>$10,880 of $16,000</b></div>
            </div>
            @break
        @case('network')
            <div class="s-app v-tree">
                <div class="s-top"><b>Maya's network</b><span>Agents Maya brought, and who they brought</span></div>
                <div class="t-tree">
                    <div class="t-node me"><i>MO</i><b>Maya</b></div>
                    <div class="t-row"><div class="t-node"><i>DB</i><b>Daniel</b><small>27 sides</small></div><div class="t-node"><i>HW</i><b>Hannah</b><small>19 sides</small></div><div class="t-node add"><i>+</i><b>Invited</b><small>2 this month</small></div></div>
                    <div class="t-row t-2"><div class="t-node"><i>JE</i><b>Jordan</b><small>by Daniel</small></div><div class="t-node"><i>LP</i><b>Lena</b><small>by Daniel</small></div></div>
                </div>
                <p class="s-legend">Revenue share under your plan</p>
            </div>
            @break
        @case('websites')
            @php($photo = fn (string $group, int $n): string => (string) \Modules\Sites\Content\DemoPhotos::url(\Modules\Sites\Content\DemoPhotos::pick($group, $n), 'card'))
            <div class="v-browser">
                <div class="b-bar"><i></i><i></i><i></i><span>lonestarrealty.com/homes/frisco</span></div>
                <div class="b-hero" style="background-image:linear-gradient(90deg,rgb(4 22 63/.85),rgb(4 22 63/.25)),url('{{ $photo('neighbourhood', 2) }}')"><b>Homes for sale in Frisco</b><span class="b-search">3 beds · under $500k · Frisco</span></div>
                <div class="b-cards">@foreach ([['$438,000', '1408 Wren Ln', '4 bd · 3 ba', 'exterior_coastal', 0], ['$389,900', '22 Elm St', '3 bd · 2 ba', 'exterior_condo', 1], ['$512,000', '9 Birch Ct', '4 bd · 3.5 ba', 'exterior_coastal', 3]] as [$price, $street, $size, $g, $k])
                    <div><span class="b-photo" style="background-image:url('{{ $photo($g, $k) }}')"></span><b>{{ $price }}</b><small>{{ $street }} · {{ $size }}</small></div>
                @endforeach</div>
                <div class="b-article"><em>New article</em>What buying a home in Frisco really costs</div>
                <div class="b-chat"><b>Ally</b>Would you like to see 1408 Wren Ln on Saturday?</div>
            </div>
            @break
        @case('studio')
            @php($photo = fn (string $group, int $n): string => (string) \Modules\Sites\Content\DemoPhotos::url(\Modules\Sites\Content\DemoPhotos::pick($group, $n), 'card'))
            <div class="v-social">
                <div class="g-post">
                    <p class="g-acct"><i>LS</i><b>lonestarrealty</b><small>Sponsored</small></p>
                    <span class="g-photo" style="background-image:url('{{ $photo('exterior_coastal', 5) }}')"><em class="g-tag">JUST LISTED</em></span>
                    <p class="g-acts">&#9825; &nbsp;&#9906; &nbsp;&#10148;</p>
                    <small class="g-cap"><b>lonestarrealty</b> 4 beds in Frisco, $438,000. Tour Saturday 10–12.</small>
                </div>
                <div class="g-story">
                    <span class="g-photo" style="background-image:url('{{ $photo('kitchen', 2) }}')"></span>
                    <span class="g-bar"><i></i></span><span class="g-play"></span>
                    <b>Reel · 0:30<br><small>Kitchen, living room, backyard</small></b>
                </div>
                <div class="g-staged">
                    <span class="g-photo" style="background-image:url('{{ $photo('living', 4) }}')"><em>AI staged</em></span>
                    <small>Living room · label added for the MLS</small>
                </div>
            </div>
            @break
        @default
            <div class="s-app">
                <div class="s-top"><b>{{ $sc['title'] }}</b><span>{{ $sc['sub'] }}</span></div>
                <ul>@foreach ($sc['rows'] as [$name, $under, $fig, $figUnder, $change, $badge, $tone])
                    <li><span class="s-name">{{ $name }}<small>{{ $under }}</small></span>
                        <span class="s-num">{{ $fig }}@if ($figUnder !== '')<small>{{ $figUnder }}</small>@endif</span>
                        <span class="{{ str_starts_with($change, '-') ? 's-down' : 's-up' }}">@if ($change !== ''){!! str_starts_with($change, '-') ? '&#9660;' : '&#9650;' !!} {{ ltrim($change, '+-') }}@endif</span>
                        @if ($badge !== '')<span class="s-score {{ $tone }}">{{ $badge }}</span>@else<span></span>@endif</li>
                @endforeach</ul>
                @if (! empty($sc['legend']))<p class="s-legend">{{ $sc['legend'] }}</p>@endif
            </div>
    @endswitch
    @if (! empty($sc['toast']))
        @php([$mark, $tTitle, $tWords, $tButton] = $sc['toast'])
        <div class="s-toast"><i>{{ $mark }}</i><span><b>{{ $tTitle }}</b>{{ $tWords }}</span><em>{{ $tButton }}</em></div>
    @endif
</div>
