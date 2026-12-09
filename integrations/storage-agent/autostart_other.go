//go:build !windows

package main

func setAutostart(on bool) error { return nil }

const canAutostart = false
