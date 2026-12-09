//go:build windows

package main

import (
	"os"
	"os/exec"
)

// setAutostart starts the app when the user signs in to Windows (HKCU Run key, no admin rights needed).
func setAutostart(on bool) error {
	key := `HKCU\Software\Microsoft\Windows\CurrentVersion\Run`
	if !on {
		return exec.Command("reg", "delete", key, "/v", "TaskMAN-Storage", "/f").Run()
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	return exec.Command("reg", "add", key, "/v", "TaskMAN-Storage", "/t", "REG_SZ", "/d", `"`+exe+`" -minimized`, "/f").Run()
}

const canAutostart = true
