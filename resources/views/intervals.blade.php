<details class="match-log intervals">
    <summary>View interval counts <svg aria-hidden="true"><use href="#down"/></svg></summary>
    <div class="scroll" tabindex="0" role="region" aria-label="{{ $unit }} by interval">
        <table>
            <thead>
                <tr><th scope="col">Interval · {{ $clock->timezone }}</th><th scope="col">{{ $unit }}</th></tr>
            </thead>
            <tbody>
                @foreach($buckets as $index => $amount)
                    <tr data-interval="{{ $index }}">
                        <th scope="row">
                            {{ $boundaries[$index] }}
                            <small>Until {{ $boundaries[$index + 1] }} (exclusive)</small>
                        </th>
                        <td>{{ number_format($amount) }} <span class="mobile-label">{{ strtolower($unit) }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>
