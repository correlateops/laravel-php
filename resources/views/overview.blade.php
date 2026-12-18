@if(($firstRun ?? false) || request()->query('setup') === '1')
    @include('correlateops::setup')
@endif
@if($alerts !== null || $detection !== null || $notifications !== null)
    <div class="response-status">
        @if($alerts !== null && isset($sections['alerts']))
            <section>
                <h2><a href="{{ $link('alerts', ['status' => 'active']) }}"><svg aria-hidden="true"><use href="#alerts"/></svg>Unresolved alerts <strong>{{ number_format(array_sum($alerts)) }}</strong></a></h2>
                <div>
                    <a href="{{ $link('alerts', ['status' => 'open']) }}">{{ number_format($alerts['open'] ?? 0) }} open</a>
                    <a href="{{ $link('alerts', ['status' => 'acknowledged']) }}">{{ number_format($alerts['acknowledged'] ?? 0) }} acknowledged</a>
                </div>
            </section>
        @endif
        @if($notifications !== null)
            <section>
                <h2><a href="{{ $link('health') }}#notifications"><svg aria-hidden="true"><use href="#delivery"/></svg>Notifications</a>
                    @if(config('correlateops.alert_webhook_enabled') !== true)<span>Off</span>@endif
                </h2>
                <div>
                    <span>{{ number_format($notifications['pending'] ?? 0) }} pending</span>
                    @if(!empty($notifications['processing']))<span>{{ number_format($notifications['processing']) }} sending</span>@endif
                    <span>{{ number_format($notifications['sent'] ?? 0) }} sent</span>
                    <span @class(['attention' => !empty($notifications['failed'])])>{{ number_format($notifications['failed'] ?? 0) }} failed</span>
                </div>
            </section>
        @endif
        @if($detection !== null)
            <section>
                <h2><a href="{{ $link('health') }}#detection"><svg aria-hidden="true"><use href="#health"/></svg>Signal detection</a></h2>
                <div>
                    @include('correlateops::detection-status')
                </div>
            </section>
        @endif
    </div>
@endif
@if($incidents !== null || $signals !== null)
    <div class="response-lists">
        @if($incidents !== null && isset($sections['incidents']))
            <section class="panel records">
                <div class="panel-title">
                    <h2>Active incidents <span>{{ number_format($incidents['total']) }}</span></h2>
                    <a href="{{ $link('incidents') }}" aria-label="View all active incidents">View all <svg aria-hidden="true"><use href="#arrow"/></svg></a>
                </div>
                <ul>
                    @forelse($incidents['rows'] as $item)
                        <li>
                            <span class="severity {{ $item->severity }}">{{ ucfirst($item->severity) }}</span>
                            <div>
                                <a href="{{ $link('incidents', ['incidentId' => $item->public_id]) }}">{{ $item->title }}</a>
                                <small>{{ ucfirst($item->status) }} · {{ $item->owner_email ?? ($item->owner_id ? 'Former admin' : 'Unassigned') }}</small>
                            </div>
                            @include('correlateops::relative-time', ['instant' => $item->updated_at])
                        </li>
                    @empty
                        <li>No incidents in progress.</li>
                    @endforelse
                </ul>
            </section>
        @endif
        @if($signals !== null && isset($sections['signals']))
            <section class="panel records">
                <div class="panel-title">
                    <h2>Recent signals <span>{{ number_format($signals['total']) }}</span></h2>
                    <a href="{{ $link('signals', $range) }}" aria-label="View all signals in this period">View all <svg aria-hidden="true"><use href="#arrow"/></svg></a>
                </div>
                <ul>
                    @forelse($signals['rows'] as $item)
                        <li>
                            <span class="severity {{ $item['severity'] }}">{{ ucfirst($item['severity']) }}</span>
                            <div>
                                <a href="{{ $link('signals', ['signalId' => $item['signal']] + $range) }}">{{ $item['class'] ?? 'Unknown exception' }}</a>
                                <small>{{ number_format($item['occurrences']) }} occurrences @if($item['route']) · {{ $item['route'] }}@endif</small>
                            </div>
                            @include('correlateops::relative-time', ['instant' => $item['last']])
                        </li>
                    @empty
                        <li>No signals in this period.</li>
                    @endforelse
                </ul>
            </section>
        @endif
    </div>
@endif
