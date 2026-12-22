package main

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"os"
	"os/exec"
	"runtime"
	"strings"
	"time"
)

var nextUpdate time.Time

// selfUpdate replaces this program with the one the TaskMAN server carries when its sha256 differs, and starts it.
// The poll answer names the hash, so nothing is downloaded otherwise. Windows only (the server carries that build).
func selfUpdate(c *config, want string) bool {
	if want == "" || runtime.GOOS != "windows" || os.Getenv("TASKMAN_STORAGE_NO_UPDATE") != "" ||
		!strings.HasPrefix(c.Server, "https://") || time.Now().Before(nextUpdate) {
		return false
	}
	nextUpdate = time.Now().Add(6 * time.Hour)
	exe, err := os.Executable()
	if err != nil {
		return false
	}
	_ = os.Remove(exe + ".old") // left by the previous update
	changed, err := replaceExe(c, exe, want)
	if err != nil {
		logf("update failed, staying on %s: %v", version, err)
		return false
	}
	if !changed {
		return false
	}
	cmd := exec.Command(exe, "-minimized")
	cmd.Stdout, cmd.Stderr = os.Stdout, os.Stderr
	if err := cmd.Start(); err != nil {
		logf("the new version did not start, going back: %v", err)
		_ = os.Remove(exe)
		_ = os.Rename(exe+".old", exe)
		return false
	}
	logf("updated: the new version is running")
	return true
}

func hashFile(p string) (string, error) {
	f, err := os.Open(p)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// replaceExe downloads the server's build next to exe, checks its hash and that it runs, and swaps it in
// (the old file stays as exe.old: Windows cannot delete a running program, but can rename it).
func replaceExe(c *config, exe, want string) (bool, error) {
	have, err := hashFile(exe)
	if err != nil || strings.EqualFold(have, want) {
		return false, err
	}
	resp, err := client.Get(c.Server + "/downloads/TaskMAN-Storage.exe")
	if err != nil {
		return false, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return false, fmt.Errorf("download: HTTP %d", resp.StatusCode)
	}
	tmp := strings.TrimSuffix(exe, ".exe") + ".new.exe"
	defer os.Remove(tmp)
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o755)
	if err != nil {
		return false, err
	}
	_, err = io.Copy(f, io.LimitReader(resp.Body, 100<<20))
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return false, err
	}
	got, err := hashFile(tmp)
	if err != nil {
		return false, err
	}
	if !strings.EqualFold(got, want) {
		return false, fmt.Errorf("the downloaded file does not match the server's sha256")
	}
	if out, err := exec.Command(tmp, "-version").Output(); err != nil || !strings.HasPrefix(string(out), "TaskMAN-Storage ") {
		return false, fmt.Errorf("the downloaded version does not run: %v", err)
	}
	if err := os.Rename(exe, exe+".old"); err != nil {
		return false, err
	}
	if err := os.Rename(tmp, exe); err != nil {
		_ = os.Rename(exe+".old", exe)
		return false, err
	}
	return true, nil
}
