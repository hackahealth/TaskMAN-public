// TaskMAN-Storage: keeps TaskMAN project files on this computer.
//
// The TaskMAN server cannot reach a home computer, so this app calls the server: it asks for files to keep (new
// versions of projects whose files are kept "on my computer"), saves them in a folder, and sends a file back whenever
// the server needs one. While it runs, the computer counts as online; when it is off, the server keeps new files and a
// cache of recent ones, and hands them over when the app runs again.
//
// First run: TaskMAN → Settings → «محل نگهداری فایل‌ها» → «رایانهٔ من» gives a pairing code. Run the app, enter the
// server address, the code and the folder. Or: TaskMAN-Storage.exe -server https://… -code ABCD-EFGH -folder D:\TaskMAN
package main

import (
	"bufio"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

const version = "1.1.0"

type config struct {
	Server string `json:"server"`
	Key    string `json:"key"`
	Folder string `json:"folder"`
	Name   string `json:"name"`
}

type job struct {
	Op      string `json:"op"`
	Version int64  `json:"version"`
	Request int64  `json:"request"`
	Key     string `json:"key"`
	Size    int64  `json:"size"`
	Sha256  string `json:"sha256"`
}

var (
	errUnpaired = errors.New("this computer is not paired (or was removed in TaskMAN)")
	client      = &http.Client{Timeout: 0}
	logFile     *os.File
)

func home() string {
	if h := os.Getenv("TASKMAN_STORAGE_HOME"); h != "" {
		return h
	}
	d, err := os.UserConfigDir()
	if err != nil {
		d = "."
	}
	return filepath.Join(d, "TaskMAN-Storage")
}

func logf(format string, a ...any) {
	line := time.Now().Format("2006-01-02 15:04:05") + "  " + fmt.Sprintf(format, a...)
	fmt.Println(line)
	if logFile != nil {
		fmt.Fprintln(logFile, line)
	}
}

func loadConfig() (*config, error) {
	b, err := os.ReadFile(filepath.Join(home(), "config.json"))
	if err != nil {
		return nil, err
	}
	var c config
	if err := json.Unmarshal(b, &c); err != nil {
		return nil, err
	}
	if c.Server == "" || c.Key == "" || c.Folder == "" {
		return nil, errors.New("incomplete config")
	}
	return &c, nil
}

func saveConfig(c *config) error {
	if err := os.MkdirAll(home(), 0o700); err != nil {
		return err
	}
	b, _ := json.MarshalIndent(c, "", "  ")
	return os.WriteFile(filepath.Join(home(), "config.json"), b, 0o600)
}

func ask(in *bufio.Reader, prompt, def string) string {
	if def != "" {
		fmt.Printf("%s [%s]: ", prompt, def)
	} else {
		fmt.Printf("%s: ", prompt)
	}
	s, _ := in.ReadString('\n')
	s = strings.TrimSpace(s)
	if s == "" {
		return def
	}
	return s
}

func pair(server, code, folder, name string) (*config, error) {
	server = strings.TrimRight(strings.TrimSpace(server), "/")
	if !strings.HasPrefix(server, "http://") && !strings.HasPrefix(server, "https://") {
		server = "https://" + server
	}
	body, _ := json.Marshal(map[string]string{"code": strings.ToUpper(strings.TrimSpace(code)), "name": name})
	resp, err := client.Post(server+"/api/storage-agent/pair", "application/json", strings.NewReader(string(body)))
	if err != nil {
		return nil, fmt.Errorf("cannot reach %s: %w", server, err)
	}
	defer resp.Body.Close()
	var out struct {
		Key   string `json:"key"`
		Name  string `json:"name"`
		Error string `json:"error"`
	}
	_ = json.NewDecoder(resp.Body).Decode(&out)
	if resp.StatusCode != 200 || out.Key == "" {
		return nil, fmt.Errorf("pairing failed (%d): %s", resp.StatusCode, out.Error)
	}
	abs, err := filepath.Abs(folder)
	if err != nil {
		return nil, err
	}
	if err := os.MkdirAll(abs, 0o755); err != nil {
		return nil, fmt.Errorf("cannot create folder %s: %w", abs, err)
	}
	c := &config{Server: server, Key: out.Key, Folder: abs, Name: out.Name}
	return c, saveConfig(c)
}

func request(c *config, method, path string, body io.Reader, size int64, ctype string) (*http.Response, error) {
	req, err := http.NewRequest(method, c.Server+path, body)
	if err != nil {
		return nil, err
	}
	req.Header.Set("X-Storage-Key", c.Key)
	req.Header.Set("User-Agent", "TaskMAN-Storage/"+version)
	if ctype != "" {
		req.Header.Set("Content-Type", ctype)
	}
	if size >= 0 && body != nil {
		req.ContentLength = size
	}
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	if resp.StatusCode == 401 {
		resp.Body.Close()
		return nil, errUnpaired
	}
	return resp, nil
}

func postJSON(c *config, path string, v any) error {
	b, _ := json.Marshal(v)
	resp, err := request(c, "POST", path, strings.NewReader(string(b)), int64(len(b)), "application/json")
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		msg, _ := io.ReadAll(io.LimitReader(resp.Body, 500))
		return fmt.Errorf("%s: HTTP %d %s", path, resp.StatusCode, msg)
	}
	return nil
}

// localPath maps a stored key ("project/folder/name.v3.ext") into the folder, refusing anything that leaves it.
func localPath(c *config, key string) (string, error) {
	clean := filepath.Clean(filepath.FromSlash(key))
	if filepath.IsAbs(clean) || clean == "." || strings.HasPrefix(clean, ".."+string(filepath.Separator)) || clean == ".." {
		return "", fmt.Errorf("bad key %q", key)
	}
	return filepath.Join(c.Folder, clean), nil
}

func fileSha(p string) (string, error) {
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

func store(c *config, j job) error {
	dest, err := localPath(c, j.Key)
	if err != nil {
		return err
	}
	if sum, err := fileSha(dest); err == nil && sum == j.Sha256 {
		return postJSON(c, fmt.Sprintf("/api/storage-agent/stored/%d", j.Version), map[string]string{"key": j.Key, "sha256": sum})
	}
	if err := os.MkdirAll(filepath.Dir(dest), 0o755); err != nil {
		return err
	}
	resp, err := request(c, "GET", fmt.Sprintf("/api/storage-agent/blob/%d", j.Version), nil, -1, "")
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return fmt.Errorf("download: HTTP %d", resp.StatusCode)
	}
	tmp := dest + ".part"
	f, err := os.Create(tmp)
	if err != nil {
		return err
	}
	h := sha256.New()
	_, err = io.Copy(io.MultiWriter(f, h), resp.Body)
	f.Close()
	if err != nil {
		os.Remove(tmp)
		return err
	}
	sum := hex.EncodeToString(h.Sum(nil))
	if sum != j.Sha256 {
		os.Remove(tmp)
		return fmt.Errorf("download of %s was damaged", j.Key)
	}
	if err := os.Rename(tmp, dest); err != nil {
		return err
	}
	logf("saved   %s (%d KB)", j.Key, (j.Size+1023)/1024)
	return postJSON(c, fmt.Sprintf("/api/storage-agent/stored/%d", j.Version), map[string]string{"key": j.Key, "sha256": sum})
}

func fetch(c *config, j job) error {
	p, err := localPath(c, j.Key)
	if err == nil {
		var f *os.File
		if f, err = os.Open(p); err == nil {
			defer f.Close()
			st, _ := f.Stat()
			var resp *http.Response
			resp, err = request(c, "PUT", fmt.Sprintf("/api/storage-agent/fetch/%d", j.Request), f, st.Size(), "application/octet-stream")
			if err == nil {
				defer resp.Body.Close()
				if resp.StatusCode == 200 {
					logf("sent    %s", j.Key)
					return nil
				}
				msg, _ := io.ReadAll(io.LimitReader(resp.Body, 300))
				err = fmt.Errorf("HTTP %d %s", resp.StatusCode, msg)
			}
		}
	}
	if errors.Is(err, errUnpaired) {
		return err
	}
	reason := "file not found on this computer"
	if err != nil && !os.IsNotExist(err) {
		reason = err.Error()
	}
	logf("missing %s: %s", j.Key, reason)
	return postJSON(c, fmt.Sprintf("/api/storage-agent/fail/%d", j.Request), map[string]string{"error": reason})
}

func run(c *config, wait int) error {
	logf("TaskMAN-Storage %s — server %s — folder %s", version, c.Server, c.Folder)
	backoff := 2 * time.Second
	online := false
	for {
		resp, err := request(c, "GET", fmt.Sprintf("/api/storage-agent/poll?wait=%d", wait), nil, -1, "")
		if errors.Is(err, errUnpaired) {
			return err
		}
		var out struct {
			Jobs []job  `json:"jobs"`
			App  string `json:"app_sha256"`
		}
		if err == nil {
			if resp.StatusCode == 200 {
				err = json.NewDecoder(resp.Body).Decode(&out)
			} else {
				err = fmt.Errorf("server answered HTTP %d", resp.StatusCode)
			}
			resp.Body.Close()
		}
		if err != nil {
			if online {
				logf("connection lost: %v", err)
			}
			online = false
			time.Sleep(backoff)
			if backoff < 60*time.Second {
				backoff *= 2
			}
			continue
		}
		if !online {
			logf("connected — this computer is online for TaskMAN")
			online = true
		}
		backoff = 2 * time.Second
		for _, j := range out.Jobs {
			var jerr error
			switch j.Op {
			case "store":
				jerr = store(c, j)
			case "fetch":
				jerr = fetch(c, j)
			}
			if errors.Is(jerr, errUnpaired) {
				return jerr
			}
			if jerr != nil {
				logf("error: %v", jerr)
			}
		}
		if len(out.Jobs) == 0 && selfUpdate(c, out.App) {
			return nil // the new version is running
		}
	}
}

func main() {
	server := flag.String("server", "", "TaskMAN address, e.g. https://task.example.com")
	code := flag.String("code", "", "pairing code from TaskMAN (Settings → where files are kept → my computer)")
	folder := flag.String("folder", "", "folder to keep the files in")
	setupOnly := flag.Bool("setup-only", false, "pair and exit")
	wait := flag.Int("poll-wait", 20, "seconds the server may hold each request")
	auto := flag.String("autostart", "", "on / off: start with Windows")
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Bool("minimized", false, "(used by the Windows start-up entry)")
	flag.Parse()
	if *showVersion {
		fmt.Println("TaskMAN-Storage " + version)
		return
	}

	_ = os.MkdirAll(home(), 0o700)
	if f, err := os.OpenFile(filepath.Join(home(), "storage.log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600); err == nil {
		logFile = f
	}
	if *auto != "" {
		if err := setAutostart(*auto == "on"); err != nil {
			logf("autostart: %v", err)
			os.Exit(1)
		}
		logf("start with Windows: %s", *auto)
		return
	}

	c, err := loadConfig()
	if err != nil || *code != "" {
		in := bufio.NewReader(os.Stdin)
		interactive := *code == "" || *server == "" || *folder == ""
		if interactive {
			fmt.Println("TaskMAN-Storage — keep TaskMAN project files on this computer")
			fmt.Println("In TaskMAN: Settings → «محل نگهداری فایل‌ها» → «رایانهٔ من» → pairing code")
			fmt.Println()
		}
		def := func(v, d string) string {
			if v != "" {
				return v
			}
			return d
		}
		s := *server
		if s == "" {
			s = ask(in, "TaskMAN address (e.g. https://task.example.com)", "")
		}
		for !strings.HasPrefix(s, "http://") && !strings.HasPrefix(s, "https://") {
			s = ask(in, "TaskMAN address must start with https:// (e.g. https://task.example.com)", "")
		}
		k := *code
		if k == "" {
			k = ask(in, "Pairing code", "")
		}
		home, _ := os.UserHomeDir()
		f := *folder
		if f == "" {
			f = ask(in, "Folder for the files", def(func() string {
				if runtime.GOOS == "windows" {
					return filepath.Join(home, "Documents", "TaskMAN Files")
				}
				return filepath.Join(home, "TaskMAN Files")
			}(), ""))
		}
		host, _ := os.Hostname()
		name := fmt.Sprintf("%s (%s)", host, runtime.GOOS)
		c, err = pair(s, k, f, name)
		if err != nil {
			logf("%v", err)
			if interactive {
				ask(in, "Press Enter to close", "")
			}
			os.Exit(1)
		}
		logf("paired with «%s» — files go to %s", c.Name, c.Folder)
		if interactive && canAutostart {
			if a := strings.ToLower(ask(in, "Start with Windows? (y/n)", "y")); a == "y" || a == "yes" {
				if err := setAutostart(true); err != nil {
					logf("autostart: %v", err)
				}
			}
		}
		if *setupOnly {
			return
		}
	}
	if err := run(c, *wait); err != nil {
		logf("%v — pair again: TaskMAN-Storage -code NEW-CODE", err)
		os.Exit(2)
	}
}
