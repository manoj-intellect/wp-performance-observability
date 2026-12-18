# Hooks and filters

"MU time" hooks run while MU plugins load. Register them from an MU plugin that loads before this one.

| Hook | Type | When | Arguments |
| --- | --- | --- | --- |
| `wpo_should_sample_request` | filter | MU time | bool, RequestContext |
| `wpo_request_context` | filter | MU time | RequestContext |
| `wpo_before_request_collection` | action | MU time, full profiles | RequestContext |
| `wpo_register_integrations` | action | MU time | IntegrationRegistry |
| `wpo_sensitive_fields` | filter | when a Redactor is built | string[] |
| `wpo_normalise_route` | filter | route normalisation | route, path |
| `wpo_register_collectors` | action | `plugins_loaded` | CollectorRegistry, Services |
| `wpo_after_request_collection` | action | shutdown | RequestContext, record |
| `wpo_before_log_write` | filter | before flush | stream => records; return a non-array to skip |
| `wpo_log_record` | filter | per record | record, stream; return a non-array to drop |
| `wpo_after_log_write` | action | after flush | written, dropped, bytes, errors |
| `wpo_register_report_types` | filter | reports | id => title, callback |
| `wpo_report_generated` | filter | reports | report, ReportBuilder |

Browser beacons do not pass through the three log-write hooks. Exceptions in your callbacks are not all caught, so keep them defensive.

## Custom collector
Implement `WPO\Contracts\CollectorInterface` (`id`, `label`, `available`, `supports`, `start`, `collect`) and enable it with `collectors.<id>.enabled = true`.

```php
add_action( 'wpo_register_collectors', function ( $registry ) {
	$registry->add( new My_Collector() );
} );
```

## Custom integration
Implement `WPO\Contracts\IntegrationInterface` (`name`, `matches`, `matches_user`) and add it on `wpo_register_integrations`.

## Custom report section
Ids match `[a-z0-9_]{1,40}` and cannot replace a built-in section. `$builder->stream( 'requests' )` yields filtered records.

```php
add_filter( 'wpo_register_report_types', function ( $types ) {
	$types['count_requests'] = array(
		'title'    => 'Request count',
		'callback' => function ( $builder ) {
			$n = 0;
			foreach ( $builder->stream( 'requests' ) as $r ) {
				++$n;
			}
			return array( 'columns' => array( 'records' ), 'rows' => array( array( 'records' => $n ) ), 'notes' => array() );
		},
	);
	return $types;
} );
```
Rows keep only the declared columns.
