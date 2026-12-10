<div class="card">
    <div class="card-body">
        @if ($records->isEmpty())
            <p class="text-body-secondary mb-0">Zatím žádné záznamy.</p>
        @else
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Kdy</th>
                            <th scope="col">Kdo</th>
                            <th scope="col">Akce</th>
                            <th scope="col">Čeho se týká</th>
                            <th scope="col">Důvod</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($records as $record)
                            <tr wire:key="audit-{{ $record->id }}">
                                <td class="text-nowrap">{{ $record->created_at->setTimezone(config('noq.default_timezone'))->format('j. n. Y H:i') }}</td>
                                <td>{{ $record->actor_name }}</td>
                                <td>{{ $record->action->label() }}</td>
                                <td class="text-break">{{ $record->subject }}</td>
                                <td class="text-break">{{ $record->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $records->links() }}</div>
        @endif
    </div>
</div>
