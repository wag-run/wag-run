# Placeholders and expressions

Summarized from the wag.run docs page "Data and placeholders". Expressions are Symfony ExpressionLanguage, made lenient: a path to missing data reads as empty instead of failing.

## What can be read

| Name | Holds |
|---|---|
| `trigger` | The trigger's data (see the node catalog) |
| `nodes.<id>.output` | An earlier node's output |
| `vars.<name>` | A workflow variable, as it is now in this run |
| `store.<key>`, `store.<key>[<item>]` | The workspace data store |
| `secrets.<key>` | A workspace secret (masked in logs; never put one in an email body) |
| `execution.id`, `.workflow`, `.trigger_type`, `.started_at`, `.trigger.type`, `.trigger.config` | The run itself |
| `item`, `loop.index`, `loop.count` | Inside a For loop |
| `loop.index`, `loop.previous` | Inside a While loop |
| `item`, `index` | In a Filter's condition (`loop.item` is the For loop's item there) |
| `error.message`, `error.attempt` | After an `error` edge |

## One placeholder or text

A field that is exactly one `{{ }}` gets the value with its type (list, number, object). Placeholders inside other text become text: empty is nothing, booleans are words, lists and objects are JSON. Conditions must be exactly one placeholder that is true or false.

## Operators

Arithmetic `+ - * / %`, comparisons, `and or not`, `in` / `not in` lists, `~` joins text, `matches '/regex/'`, `a ? b : c`, `a ?? b`, literals `'x'`, `42`, `true`, `null`, `[1, 2]`, `{'a': 1}`. Object literals can be indexed: `{'a': 'x', 'b': 'y'}[trigger.values.choice]`.

## Helper functions (the only ones that exist)

Call a helper on the value it works on, and chain them left to right: `trigger.values.name.trim().upper()`. `now()` has no value, so it is written on its own. Quoted text, lists, objects, and decimals take a call directly (`'a,b'.split(',')`, `[3, 7].max()`); put anything else in parentheses first, such as arithmetic or a whole number: `(a + b).round()`, `(42).string()`. `value?.upper()` gives nothing, not `''`, when the value is missing.

- Text: `.lower()`, `.upper()`, `.capitalize()`, `.title()`, `.trim()`, `.replace(search, with)`, `.split(sep=',', limit)`, `.slug()`, `pattern.format(...)`, `.escape()`, `.strip_tags()`, `.url_encode()`
- Numbers: `.int()`, `.float()`, `.round(decimals)`, `.abs()`, `a.min(b, ...)` or `list.min()`, `a.max(b, ...)` or `list.max()`, `.number_format(decimals, point, thousands)`
- Lists and objects: `.length()`, `.first()`, `.last()`, `.slice(start, length)`, `.join(glue)`, `.column(key)`, `.sum()`, `.sort()`, `.reverse()`, `.unique()`, `a.merge(b)`, `.keys()`, `.values()`, `.empty()`, `.default(fallback)`
- Dates: `now()`, `.date(format='Y-m-d H:i:s', timezone)`, `.add_days(days)`, `.timestamp()` (PHP date letters)
- Encoding: `.json_encode()`, `.json_decode()`, `.string()`, `.base64_encode()`, `.base64_decode()`, `.sha256()`
- Files: `file.text()`, `file.base64()` (up to 1 MB)

If a function isn't listed here, don't use it: nothing catches an unknown function until the step that uses it runs and fails.

A call can also be written as a function with the value as the first argument: `upper(trigger.values.name)` means the same as `trigger.values.name.upper()`. Both forms run, and a workflow may use either. Write calls on the value, to match the examples, and leave the function form alone where you find it.

## Recipes

- JSON body for an HTTP call: `{"name": {{ trigger.values.name.json_encode() }}, "amount": {{ trigger.values.amount }}}`. `json_encode` quotes and escapes strings safely.
- Domain from an email: `{{ trigger.values.email.split('@').last() }}`
- Due date from a variable: `{{ now().add_days(vars.response_days).date('j F Y') }}`
- Time after N hours: `{{ (now().timestamp() + trigger.values.hours * 3600).date('H:i T, j M') }}`
- Quarter label: `Q{{ ((trigger.scheduled_at.date('n').int() + 2) / 3).int() }}`
- Lines from a textarea as a list: `{{ x.default('').trim().empty() ? [] : x.trim().split('\n') }}`
- One of several branches' values: `{{ nodes.a.output.comment.default(nodes.b.output.comment.default('none')) }}`
- Highest rating of two: `{{ 'critical' in [a, b] ? 'critical' : ('high' in [a, b] ? 'high' : 'low') }}`
