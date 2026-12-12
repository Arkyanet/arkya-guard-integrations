<div class="row">
    <div class="col-xs-12">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">{{ $texts->get('admin.keyTitle') }}</h3>
            </div>
            <div class="box-body">
                <p>{{ $texts->get('admin.intro') }}</p>
                @if ($keySuffix !== null)
                    <p class="text-success">{{ $texts->get('admin.keyConfigured', ['suffix' => $keySuffix]) }}</p>
                @else
                    <p class="text-muted">{{ $texts->get('admin.keyMissing') }}</p>
                @endif
                @if ($error !== null)
                    <div class="alert alert-danger">{{ $texts->get('admin.apiError', ['code' => $error]) }}</div>
                @endif
                <form action="{{ $root }}" method="POST" autocomplete="off">
                    <div class="form-group">
                        <label class="control-label" for="ipguard-api-key">{{ $texts->get('admin.keyLabel') }}</label>
                        <input type="password" class="form-control" id="ipguard-api-key" name="api_key" placeholder="agk_…" autocomplete="new-password" required />
                        <p class="text-muted"><small>{{ $texts->get('admin.keyHelp') }}</small></p>
                    </div>
                    {{ csrf_field() }}
                    <button type="submit" name="_method" value="PATCH" class="btn btn-primary btn-sm">{{ $texts->get('admin.save') }}</button>
                </form>
            </div>
            @if ($keySuffix !== null)
                <div class="box-footer">
                    <form action="{{ $root }}" method="POST" style="display: inline-block;">
                        {{ csrf_field() }}
                        <button type="submit" class="btn btn-default btn-sm">{{ $texts->get('admin.test') }}</button>
                    </form>
                    <form action="{{ $root }}/links/0" method="POST" style="display: inline-block;">
                        {{ csrf_field() }}
                        <button type="submit" name="_method" value="DELETE" class="btn btn-default btn-sm">{{ $texts->get('admin.purgeLinks') }}</button>
                    </form>
                    <form action="{{ $root }}/key/0" method="POST" style="display: inline-block;" class="pull-right">
                        {{ csrf_field() }}
                        <button type="submit" name="_method" value="DELETE" class="btn btn-danger btn-sm">{{ $texts->get('admin.remove') }}</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
</div>

@if ($keySuffix !== null && $error === null)
    <div class="row">
        <div class="col-xs-12">
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">{{ $texts->get('admin.allocationsTitle') }}</h3>
                </div>
                <div class="box-body table-responsive no-padding">
                    @if (count($rows) === 0)
                        <p class="text-muted" style="padding: 10px 15px;">{{ $texts->get('admin.noAllocations') }}</p>
                    @else
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>{{ $texts->get('admin.allocation') }}</th>
                                    <th>{{ $texts->get('admin.server') }}</th>
                                    <th>{{ $texts->get('admin.current') }}</th>
                                    <th>{{ $texts->get('admin.profile') }}</th>
                                    <th>{{ $texts->get('admin.proto') }}</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td><code>{{ $row['address'] }}:{{ $row['port'] }}</code></td>
                                        <td>{{ $row['server'] ?? $texts->get('admin.unassigned') }}</td>
                                        <td>
                                            @if ($row['current'] === null)
                                                <span class="text-muted">{{ $texts->get('admin.noProfile') }}</span>
                                            @else
                                                {{ $texts->get('admin.profile.' . $row['current']['profile']) }}
                                                ({{ $texts->get('admin.proto.' . $row['current']['proto']) }})
                                                @if ($row['current']['from'] !== $row['current']['to'])
                                                    <span class="label label-default">{{ $texts->get('admin.inRangeShort', ['range' => $row['current']['from'] . '-' . $row['current']['to']]) }}</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            <select name="profile" class="form-control input-sm" form="ipguard-row-{{ $row['allocationId'] }}">
                                                <option value="">{{ $texts->get('admin.noProfile') }}</option>
                                                @foreach ($profiles as $profile)
                                                    <option value="{{ $profile }}" @if (($row['current']['profile'] ?? null) === $profile && ($row['current']['from'] ?? null) === ($row['current']['to'] ?? null)) selected @endif>{{ $texts->get('admin.profile.' . $profile) }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td>
                                            <select name="proto" class="form-control input-sm" form="ipguard-row-{{ $row['allocationId'] }}">
                                                <option value="">{{ $texts->get('admin.proto.auto') }}</option>
                                                @foreach ($protos as $proto)
                                                    <option value="{{ $proto }}">{{ $texts->get('admin.proto.' . $proto) }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td class="text-right">
                                            <form action="{{ $root }}" method="POST" id="ipguard-row-{{ $row['allocationId'] }}">
                                                <input type="hidden" name="allocation_id" value="{{ $row['allocationId'] }}" />
                                                {{ csrf_field() }}
                                                <button type="submit" name="_method" value="PUT" class="btn btn-primary btn-sm">{{ $texts->get('admin.save') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-xs-12">
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">{{ $texts->get('admin.leasedTitle') }}</h3>
                </div>
                <div class="box-body table-responsive no-padding">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>IP</th>
                                <th>{{ $texts->get('admin.status') }}</th>
                                <th>{{ $texts->get('admin.ports') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ips as $ip)
                                <tr>
                                    <td><code>{{ $ip['ip'] }}</code> @if (!empty($ip['label'])) <span class="text-muted">{{ $ip['label'] }}</span> @endif</td>
                                    <td>{{ $ip['status'] ?? '' }}</td>
                                    <td>
                                        @foreach (is_array($ip['ports'] ?? null) ? $ip['ports'] : [] as $port)
                                            <span class="label label-default">{{ $port['from'] ?? '' }}@if (($port['to'] ?? null) !== ($port['from'] ?? null))-{{ $port['to'] ?? '' }}@endif/{{ $port['proto'] ?? '' }} {{ $port['profile'] ?? '' }}</span>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endif
