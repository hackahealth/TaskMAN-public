package main

import (
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
)

func TestReplaceExe(t *testing.T) {
	dir := t.TempDir()
	good := []byte("#!/bin/sh\necho 'TaskMAN-Storage 9.9.9'\n")
	body := good
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write(body) }))
	defer srv.Close()
	c := &config{Server: srv.URL}
	exe := filepath.Join(dir, "app")
	sum := func(b []byte) string {
		p := filepath.Join(dir, "sum")
		_ = os.WriteFile(p, b, 0o600)
		h, _ := hashFile(p)
		return h
	}
	reset := func() { _ = os.WriteFile(exe, []byte("old"), 0o755) }
	is := func(want string) {
		t.Helper()
		if b, _ := os.ReadFile(exe); string(b) != want {
			t.Fatalf("exe is %q", b)
		}
	}

	reset()
	if ch, err := replaceExe(c, exe, sum([]byte("old"))); ch || err != nil {
		t.Fatal("same hash must do nothing", ch, err)
	}
	if ch, err := replaceExe(c, exe, sum([]byte("other"))); ch || err == nil {
		t.Fatal("wrong hash must fail")
	}
	is("old")
	body = []byte("#!/bin/sh\nexit 1\n")
	if ch, err := replaceExe(c, exe, sum(body)); ch || err == nil {
		t.Fatal("a program that does not run must fail")
	}
	is("old")
	body = good
	if ch, err := replaceExe(c, exe, sum(good)); !ch || err != nil {
		t.Fatal(ch, err)
	}
	is(string(good))
	if b, _ := os.ReadFile(exe + ".old"); string(b) != "old" {
		t.Fatal("old version not kept")
	}
}
