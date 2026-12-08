// Command wag-plugin-host is the Go host for wag plugins: a static binary that
// runs one plugin step in QuickJS, compiled to WebAssembly and run by wazero.
// It needs no Node, no native addon, and no cgo.
//
// The PHP queue worker starts one per step with an empty environment and the
// one bundle it may read:
//
//	wag-plugin-host --bundle /path/to/dist/index.mjs [--cache-dir /path/to/cache]
//
// It speaks the same line-delimited JSON-RPC 2.0 over stdin and stdout as the
// Node host (plugins/host/plugin-host.mjs), and passes the same conformance
// suite (plugins/conformance):
//
//	PHP  -> host  {"id":1,"method":"invoke","params":{...}}            one per process
//	host -> PHP   {"id":"c1","method":"http.request","params":{...}}   a ctx call
//	PHP  -> host  {"id":"c1","result":{...}}                           its answer
//	host -> PHP   {"id":1,"result":{"value":...,"logs":[...]}}         and exit
//
// The plugin sees standard JavaScript only: the sandbox has no filesystem, no
// environment, no network, no timers, and its stdout goes nowhere. Its time is
// capped by cancelling the wasm runtime, and its memory twice: by QuickJS, and
// by a hard ceiling on the wasm memory that nothing inside can get past.
package main

import (
	"bufio"
	"context"
	_ "embed"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"math"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/fastschema/qjs"
)

const (
	protocolVersion = 1
	sdkMajor        = 1
	maxOutputBytes  = 5 * 1024 * 1024

	// memoryHeadroomMB is what the wasm memory may hold beyond the plugin's
	// own limit: QuickJS itself, its stack, and what it allocates outside
	// its accounting.
	memoryHeadroomMB = 32
)

var errorCodes = map[string]int{
	"parse":            -32700,
	"invalid_request":  -32600,
	"method_not_found": -32601,
	"timeout":          1001,
	"memory_limit":     1002,
	"plugin_error":     1003,
	"bad_bundle":       1004,
	"host_unavailable": 1004,
	"contract":         1005,
	"output_too_large": 1006,
}

//go:embed bootstrap.js
var bootstrapSource string

// hostError is a failure the host reports with a kind PHP understands.
type hostError struct {
	kind    string
	message string
}

func (e *hostError) Error() string { return e.message }

func fail(kind, format string, args ...any) *hostError {
	return &hostError{kind: kind, message: fmt.Sprintf(format, args...)}
}

type message struct {
	JSONRPC string          `json:"jsonrpc,omitempty"`
	ID      json.RawMessage `json:"id,omitempty"`
	Method  string          `json:"method,omitempty"`
	Params  json.RawMessage `json:"params,omitempty"`
	Result  json.RawMessage `json:"result,omitempty"`
	Error   json.RawMessage `json:"error,omitempty"`
}

type invokeParams struct {
	Protocol *float64                   `json:"protocol"`
	SDK      any                        `json:"sdk"`
	Bundle   string                     `json:"bundle"`
	Target   struct{ Kind, Key string } `json:"target"`
	Call     string                     `json:"call"`
	Args     json.RawMessage            `json:"args"`
	Limits   struct {
		TimeoutMs *float64 `json:"timeoutMs"`
		MemoryMb  *float64 `json:"memoryMb"`
	} `json:"limits"`
}

// output writes whole JSON-RPC messages to stdout, one per line.
type output struct {
	mu     sync.Mutex
	writer *bufio.Writer
}

func (o *output) send(m message) {
	m.JSONRPC = "2.0"
	line, err := json.Marshal(m)
	if err != nil {
		return
	}

	o.mu.Lock()
	defer o.mu.Unlock()
	o.writer.Write(line)
	o.writer.WriteByte('\n')
	o.writer.Flush()
}

func (o *output) sendError(id json.RawMessage, kind, text string) {
	if id == nil {
		id = json.RawMessage("null")
	}

	body, _ := json.Marshal(map[string]any{"code": errorCodes[kind], "message": text, "data": map[string]string{"kind": kind}})
	o.send(message{ID: id, Error: body})
}

func main() {
	bundle := flag.String("bundle", "", "the one plugin bundle this process may read")
	cacheDir := flag.String("cache-dir", "", "where to keep QuickJS compiled for this machine, so later steps start faster")
	flag.Parse()

	out := &output{writer: bufio.NewWriter(os.Stdout)}
	incoming := make(chan message, 64)
	go read(os.Stdin, incoming, out)

	for request := range incoming {
		if request.Method == "" {
			continue
		}

		if request.Method != "invoke" {
			out.sendError(request.ID, "method_not_found", fmt.Sprintf("Unknown method %s.", request.Method))
			continue
		}

		var params invokeParams
		if err := json.Unmarshal(request.Params, &params); err != nil {
			out.sendError(request.ID, "invalid_request", "The invoke params are not valid.")
			os.Exit(0)
		}

		result, herr := (&step{params: params, bundleFlag: *bundle, cacheDir: *cacheDir, out: out, incoming: incoming}).run()
		if herr != nil {
			out.sendError(request.ID, herr.kind, herr.message)
		} else {
			out.send(message{ID: request.ID, Result: result})
		}

		os.Exit(0)
	}
}

// read parses stdin into messages until it closes. A line that isn't JSON is
// answered with a parse error and skipped.
func read(input io.Reader, incoming chan<- message, out *output) {
	scanner := bufio.NewScanner(input)
	scanner.Buffer(make([]byte, 64*1024), 16*1024*1024)

	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" {
			continue
		}

		var m message
		if err := json.Unmarshal([]byte(line), &m); err != nil {
			out.sendError(nil, "parse", "The message is not JSON.")
			continue
		}

		incoming <- m
	}

	close(incoming)
}

// step is one invoke: one plugin entry point, run once, in its own runtime.
type step struct {
	params     invokeParams
	bundleFlag string
	cacheDir   string
	out        *output
	incoming   <-chan message

	ctx       context.Context
	timeoutMs int
	memoryMb  int

	calls   int
	pending map[string]bool

	done       bool
	doneJSON   string
	doneThrown string
}

func (s *step) run() (result json.RawMessage, herr *hostError) {
	if s.params.Protocol == nil || *s.params.Protocol != protocolVersion {
		return nil, fail("contract", "This host speaks protocol %d, not %s.", protocolVersion, describe(s.params.Protocol))
	}

	if sdk, ok := leadingInt(s.params.SDK); !ok || sdk > sdkMajor {
		return nil, fail("contract", "The plugin needs SDK %v; this host supports up to %d.", s.params.SDK, sdkMajor)
	}

	s.timeoutMs = clamp(s.params.Limits.TimeoutMs, 30000, 1, 15*60*1000)
	s.memoryMb = clamp(s.params.Limits.MemoryMb, 64, 8, 1024)

	source, herr := s.readBundle()
	if herr != nil {
		return nil, herr
	}

	ctx, cancel := context.WithTimeout(context.Background(), time.Duration(s.timeoutMs)*time.Millisecond)
	defer cancel()
	s.ctx = ctx

	// The runtime panics when its module is closed under it, which is how a
	// timeout stops code that never yields.
	defer func() {
		if recovered := recover(); recovered != nil {
			result, herr = nil, s.translate(fmt.Errorf("%v", recovered), "plugin_error")
		}
	}()

	qjs.WasmMemoryLimitPages = uint32((s.memoryMb + memoryHeadroomMB) * 1024 / 64)
	qjs.DisableFilesystem = true

	runtime, err := qjs.New(qjs.Option{
		Context:            ctx,
		CloseOnContextDone: true,
		CacheDir:           s.cacheDir,
		MemoryLimit:        s.memoryMb * 1024 * 1024,
		MaxStackSize:       256 * 1024,
		Stdout:             io.Discard,
		Stderr:             io.Discard,
	})
	if err != nil {
		return nil, s.translate(err, "host_unavailable")
	}
	defer func() {
		defer func() { _ = recover() }()
		runtime.Close()
	}()

	js := runtime.Context()
	s.pending = map[string]bool{}
	js.SetFunc("__wagSend", s.sendCall)
	js.SetFunc("__wagDone", s.finish)

	host, err := js.Eval("bootstrap.js", qjs.Code(bootstrapSource))
	if err != nil {
		return nil, s.translate(err, "host_unavailable")
	}

	plugin, err := js.Eval("file:///plugin.mjs", qjs.Code(source), qjs.TypeModule())
	if err != nil {
		return nil, s.translate(err, "bad_bundle", "The plugin bundle could not be loaded: ")
	}

	args := s.params.Args
	if len(args) == 0 || string(args) == "null" {
		args = json.RawMessage("{}")
	}

	if _, err := host.InvokeJS("start", plugin, js.NewString(s.params.Target.Kind), js.NewString(s.params.Target.Key), js.NewString(s.params.Call), js.NewString(string(args))); err != nil {
		return nil, s.translate(err, "plugin_error")
	}

	if err := s.runJobs(js); err != nil {
		return nil, s.translate(err, "plugin_error")
	}

	for !s.done {
		if err := s.awaitAnswer(host, js); err != nil {
			return nil, err
		}
	}

	return s.outcome()
}

// readBundle reads the bundle, which must be the one this process was started for.
func (s *step) readBundle() (string, *hostError) {
	if s.bundleFlag == "" || !samePath(s.bundleFlag, s.params.Bundle) {
		return "", fail("bad_bundle", "The plugin bundle could not be read: this host was started for another bundle.")
	}

	source, err := os.ReadFile(s.bundleFlag)
	if err != nil {
		return "", fail("bad_bundle", "The plugin bundle could not be read: %v", err)
	}

	return string(source), nil
}

// awaitAnswer waits for PHP to answer a ctx call, hands the answer to the
// plugin, and runs what it unblocks. With no call outstanding nothing can
// settle the step, so it waits for the timeout.
func (s *step) awaitAnswer(host *qjs.Value, js *qjs.Context) *hostError {
	select {
	case <-s.ctx.Done():
		return s.timedOut()

	case m, open := <-s.incoming:
		if !open {
			// PHP went away; nobody is waiting for the result.
			os.Exit(0)
		}

		if m.Method != "" {
			kind, text := "method_not_found", fmt.Sprintf("Unknown method %s.", m.Method)
			if m.Method == "invoke" {
				kind, text = "invalid_request", "A host process runs one step."
			}
			s.out.sendError(m.ID, kind, text)

			return nil
		}

		var id string
		if json.Unmarshal(m.ID, &id) != nil || !s.pending[id] {
			return nil
		}
		delete(s.pending, id)

		answer := map[string]json.RawMessage{"result": m.Result}
		if len(m.Error) > 0 {
			answer = map[string]json.RawMessage{"error": m.Error}
		} else if len(m.Result) == 0 {
			answer["result"] = json.RawMessage("null")
		}
		encoded, _ := json.Marshal(answer)

		if _, err := host.InvokeJS("deliver", js.NewString(id), js.NewString(string(encoded))); err != nil {
			return s.translate(err, "plugin_error")
		}

		if err := s.runJobs(js); err != nil {
			return s.translate(err, "plugin_error")
		}

		return nil
	}
}

// runJobs runs the promise jobs pending in the runtime: evaluating anything
// drains them before it returns.
func (s *step) runJobs(js *qjs.Context) error {
	_, err := js.Eval("jobs.js", qjs.Code("undefined"))

	return err
}

// sendCall is __wagSend(method, paramsJson): it sends a ctx call to PHP and
// returns the id the answer will carry.
func (s *step) sendCall(this *qjs.This) (*qjs.Value, error) {
	args := this.Args()
	if len(args) < 2 {
		return nil, errors.New("__wagSend needs a method and params")
	}

	params := json.RawMessage(args[1].String())
	if !json.Valid(params) {
		params = json.RawMessage("null")
	}

	s.calls++
	id := fmt.Sprintf("c%d", s.calls)
	s.pending[id] = true
	encodedID, _ := json.Marshal(id)
	s.out.send(message{ID: encodedID, Method: args[0].String(), Params: params})

	return this.Context().NewString(id), nil
}

// finish is __wagDone(json, thrownJson): the step settled.
func (s *step) finish(this *qjs.This) (*qjs.Value, error) {
	args := this.Args()
	if len(args) >= 2 {
		s.done = true
		s.doneJSON = args[0].String()
		s.doneThrown = args[1].String()
	}

	return this.Context().NewUndefined(), nil
}

func (s *step) outcome() (json.RawMessage, *hostError) {
	if s.ctx.Err() != nil {
		return nil, s.timedOut()
	}

	if s.doneThrown != "" {
		var thrown struct{ Name, Message string }
		_ = json.Unmarshal([]byte(s.doneThrown), &thrown)

		if thrown.Name == "InternalError" && strings.Contains(strings.ToLower(thrown.Message), "out of memory") {
			return nil, s.outOfMemory()
		}

		return nil, fail("plugin_error", "%s", thrown.Message)
	}

	if len(s.doneJSON) > maxOutputBytes {
		return nil, fail("output_too_large", "The step returned more than %d bytes.", maxOutputBytes)
	}

	var answer struct {
		Missing bool            `json:"missing"`
		Value   json.RawMessage `json:"value"`
		Logs    json.RawMessage `json:"logs"`
	}
	if err := json.Unmarshal([]byte(s.doneJSON), &answer); err != nil {
		return nil, fail("plugin_error", "The step's result is not JSON: %v", err)
	}

	if answer.Missing {
		return nil, fail("bad_bundle", "The plugin has no %s() for %s \"%s\".", s.params.Call, s.params.Target.Kind, s.params.Target.Key)
	}

	return json.RawMessage(s.doneJSON), nil
}

// translate turns a runtime error into the failure PHP sees: a timeout or
// the memory cap when either explains it, otherwise $kind.
func (s *step) translate(err error, kind string, prefix ...string) *hostError {
	if s.ctx != nil && s.ctx.Err() != nil {
		return s.timedOut()
	}

	text := firstLine(err.Error())
	if strings.Contains(strings.ToLower(text), "out of memory") {
		return s.outOfMemory()
	}

	return fail(kind, "%s%s", strings.Join(prefix, ""), text)
}

func (s *step) timedOut() *hostError {
	return fail("timeout", "The step took longer than %d ms.", s.timeoutMs)
}

func (s *step) outOfMemory() *hostError {
	return fail("memory_limit", "The step used more than %d MB of memory.", s.memoryMb)
}

func samePath(a, b string) bool {
	if b == "" {
		return false
	}

	resolve := func(path string) string {
		if abs, err := filepath.Abs(path); err == nil {
			path = abs
		}
		if real, err := filepath.EvalSymlinks(path); err == nil {
			path = real
		}

		return filepath.Clean(path)
	}

	return resolve(a) == resolve(b)
}

// leadingInt reads the major version the way the Node host does: the
// integer a string or number starts with.
func leadingInt(value any) (int, bool) {
	text := strings.TrimSpace(fmt.Sprint(value))
	if value == nil {
		text = ""
	}

	end := 0
	for end < len(text) && (text[end] >= '0' && text[end] <= '9' || end == 0 && text[end] == '-') {
		end++
	}

	number, err := strconv.Atoi(text[:end])

	return number, err == nil
}

func clamp(value *float64, fallback, low, high int) int {
	if value == nil || math.IsNaN(*value) {
		return fallback
	}

	return int(math.Max(float64(low), math.Min(*value, float64(high))))
}

func describe(value *float64) string {
	if value == nil {
		return "undefined"
	}

	return strconv.FormatFloat(*value, 'f', -1, 64)
}

func firstLine(text string) string {
	text = strings.TrimSpace(text)
	if index := strings.IndexByte(text, '\n'); index >= 0 {
		return text[:index]
	}

	return text
}
