module github.com/wag-run/wag-run/plugins/host-go

go 1.26

require github.com/fastschema/qjs v0.0.6

require github.com/tetratelabs/wazero v1.9.0 // indirect

// fastschema/qjs with two patches: a hard wasm memory ceiling, and no filesystem.
replace github.com/fastschema/qjs => ./third_party/qjs
