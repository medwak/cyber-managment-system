// Cyber cafe PC agent. C# 5 / .NET Framework 4.x (built into Windows 10/11).
//   CyberAgent.exe service     run as the Windows service (installed by install.ps1)
//   CyberAgent.exe ui [port]   lock screen + time display, started at every logon
//   CyberAgent.exe console     run the service logic in a terminal (testing)
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net;
using System.Net.Security;
using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;
using System.ServiceProcess;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;

namespace CyberAgent
{
    static class Paths
    {
        public static readonly string Dir = Environment.GetEnvironmentVariable("CYBER_AGENT_DIR")
            ?? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "CyberAgent");
        public static string Config { get { return Path.Combine(Dir, "config.json"); } }
        public static string Token { get { return Path.Combine(Dir, "token.txt"); } }
        public static string LogFile { get { return Path.Combine(Dir, "agent.log"); } }
    }

    static class Log
    {
        static readonly object gate = new object();
        public static bool ToConsole;
        public static void Write(string msg)
        {
            if (ToConsole) Console.WriteLine(msg);
            try
            {
                lock (gate)
                {
                    Directory.CreateDirectory(Paths.Dir);
                    FileInfo fi = new FileInfo(Paths.LogFile);
                    if (fi.Exists && fi.Length > 1000000) fi.Delete();
                    File.AppendAllText(Paths.LogFile, DateTime.Now.ToString("s") + " " + msg + "\r\n");
                }
            }
            catch { }
        }
    }

    class Config
    {
        public string Server = "";
        public string Thumbprint = "";
        public string EnrolCode = "";
        public int Port = 47800;
        public List<string> Exempt = new List<string>();

        public static Config Load()
        {
            Dictionary<string, object> d = (Dictionary<string, object>)new JavaScriptSerializer().DeserializeObject(File.ReadAllText(Paths.Config));
            Config c = new Config();
            c.Server = Str(d, "server").TrimEnd('/');
            c.Thumbprint = Str(d, "thumbprint").Replace(" ", "").Replace(":", "");
            c.EnrolCode = Str(d, "enrol_code");
            if (d.ContainsKey("port")) c.Port = Convert.ToInt32(d["port"]);
            if (d.ContainsKey("exempt_users") && d["exempt_users"] is object[])
                foreach (object o in (object[])d["exempt_users"]) c.Exempt.Add(Convert.ToString(o));
            if (c.Server == "") throw new Exception("config.json has no server address");
            return c;
        }
        static string Str(Dictionary<string, object> d, string k)
        {
            return d.ContainsKey(k) && d[k] != null ? Convert.ToString(d[k]) : "";
        }
    }

    static class Http
    {
        // Returns the response body; status is the HTTP status, or 0 if the server could not be reached.
        public static string Send(string method, string url, string json, string token, int timeoutMs, out int status)
        {
            status = 0;
            try
            {
                HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
                req.Method = method;
                req.Timeout = timeoutMs;
                req.ReadWriteTimeout = timeoutMs;
                req.Proxy = null;
                if (token != null) req.Headers["X-Device-Token"] = token;
                if (json != null)
                {
                    req.ContentType = "application/json";
                    byte[] b = Encoding.UTF8.GetBytes(json);
                    req.ContentLength = b.Length;
                    using (Stream s = req.GetRequestStream()) s.Write(b, 0, b.Length);
                }
                using (HttpWebResponse r = (HttpWebResponse)req.GetResponse())
                {
                    status = (int)r.StatusCode;
                    using (StreamReader sr = new StreamReader(r.GetResponseStream(), Encoding.UTF8)) return sr.ReadToEnd();
                }
            }
            catch (WebException ex)
            {
                HttpWebResponse r = ex.Response as HttpWebResponse;
                if (r == null) return null;
                status = (int)r.StatusCode;
                using (r) using (StreamReader sr = new StreamReader(r.GetResponseStream(), Encoding.UTF8)) return sr.ReadToEnd();
            }
            catch (Exception) { return null; }
        }

        /// Trust either the normal certificate chain, or one specific certificate pinned by thumbprint.
        public static void Configure(string thumbprint)
        {
            ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072; // TLS 1.2
            ServicePointManager.Expect100Continue = false;
            ServicePointManager.ServerCertificateValidationCallback = delegate (object s, X509Certificate cert, X509Chain chain, SslPolicyErrors errs)
            {
                if (string.IsNullOrEmpty(thumbprint)) return errs == SslPolicyErrors.None;
                return string.Equals(new X509Certificate2(cert).Thumbprint, thumbprint, StringComparison.OrdinalIgnoreCase);
            };
        }
    }

    static class Json
    {
        static readonly JavaScriptSerializer js = new JavaScriptSerializer();
        public static Dictionary<string, object> Parse(string s)
        {
            if (string.IsNullOrEmpty(s)) return null;
            try { return js.DeserializeObject(s) as Dictionary<string, object>; } catch { return null; }
        }
        public static string Write(object o) { return js.Serialize(o); }
        public static object Get(Dictionary<string, object> d, string k)
        {
            object v; return d != null && d.TryGetValue(k, out v) ? v : null;
        }
    }

    static class Win
    {
        [DllImport("kernel32.dll")] static extern uint WTSGetActiveConsoleSessionId();
        [DllImport("wtsapi32.dll", EntryPoint = "WTSQuerySessionInformationW", CharSet = CharSet.Unicode)]
        static extern bool WTSQuerySessionInformation(IntPtr h, uint sid, int cls, out IntPtr buf, out uint bytes);
        [DllImport("wtsapi32.dll")] static extern void WTSFreeMemory(IntPtr p);
        [DllImport("wtsapi32.dll")] static extern bool WTSLogoffSession(IntPtr h, uint sid, bool wait);

        public static bool IsWindows { get { return Environment.OSVersion.Platform == PlatformID.Win32NT; } }

        /// Name of the user signed in at the keyboard, or null if nobody is.
        public static string ConsoleUser()
        {
            if (!IsWindows) return null;
            uint sid = WTSGetActiveConsoleSessionId();
            if (sid == 0xFFFFFFFF) return null;
            IntPtr buf; uint n;
            if (!WTSQuerySessionInformation(IntPtr.Zero, sid, 5, out buf, out n)) return null;
            try { string u = Marshal.PtrToStringUni(buf); return string.IsNullOrEmpty(u) ? null : u; }
            finally { WTSFreeMemory(buf); }
        }

        public static void LogoffConsole()
        {
            if (!IsWindows) return;
            uint sid = WTSGetActiveConsoleSessionId();
            if (sid != 0xFFFFFFFF) WTSLogoffSession(IntPtr.Zero, sid, false);
        }

        public static void Run(string exe, string args)
        {
            try { Process.Start(new ProcessStartInfo(exe, args) { CreateNoWindow = true, UseShellExecute = false }); }
            catch (Exception e) { Log.Write("run " + exe + ": " + e.Message); }
        }
    }

    /// The service logic: talks to the counter server, counts down locally, runs commands, guards the lock screen.
    class Core
    {
        const int WatchdogSeconds = 25;

        readonly Config cfg;
        readonly string bootId = Guid.NewGuid().ToString("N");
        readonly object gate = new object();
        readonly Stopwatch clock = Stopwatch.StartNew();
        readonly AutoResetEvent refresh = new AutoResetEvent(false);
        readonly HashSet<long> handled = new HashSet<long>();
        string token;
        Dictionary<string, object> state;       // last answer from the server
        bool serverOk;
        long receivedMs;
        string message = "";
        long messageId;
        long lastUiMs;
        long userSinceMs = -1;
        volatile bool stopping;
        HttpListener listener;

        public Core(Config c)
        {
            cfg = c;
            Http.Configure(c.Thumbprint);
            try { if (File.Exists(Paths.Token)) token = File.ReadAllText(Paths.Token).Trim(); } catch { }
            if (string.IsNullOrEmpty(token)) token = null;
            lastUiMs = clock.ElapsedMilliseconds;
        }

        public void Start()
        {
            Thread a = new Thread(Loop); a.IsBackground = true; a.Start();
            Thread b = new Thread(ServeLocal); b.IsBackground = true; b.Start();
            Log.Write("agent started, boot " + bootId);
        }

        public void Stop()
        {
            stopping = true;
            refresh.Set();
            try { if (listener != null) listener.Close(); } catch { }
        }

        void Loop()
        {
            while (!stopping)
            {
                try
                {
                    if (token == null) Enrol();
                    if (token != null) Heartbeat();
                    Watchdog();
                }
                catch (Exception e) { Log.Write("loop: " + e.Message); }
                refresh.WaitOne(5000);
            }
        }

        void Enrol()
        {
            if (cfg.EnrolCode == "") return;
            int st;
            string r = Http.Send("POST", cfg.Server + "/api/agent/register", Json.Write(new Dictionary<string, object> { { "code", cfg.EnrolCode } }), null, 5000, out st);
            Dictionary<string, object> d = st == 200 ? Json.Parse(r) : null;
            string t = d == null ? null : Convert.ToString(Json.Get(d, "token"));
            if (!string.IsNullOrEmpty(t))
            {
                token = t;
                Directory.CreateDirectory(Paths.Dir);
                File.WriteAllText(Paths.Token, t);
                Log.Write("enrolled");
            }
            else if (st != 0) Log.Write("enrolment refused (status " + st + "); check the code in config.json");
        }

        void Heartbeat()
        {
            int st;
            string r = Http.Send("POST", cfg.Server + "/api/agent/heartbeat", Json.Write(new Dictionary<string, object> { { "boot_id", bootId } }), token, 4000, out st);
            if (st == 401)
            {
                Log.Write("server does not know this PC; enrolment needed again");
                token = null;
                try { File.Delete(Paths.Token); } catch { }
                lock (gate) serverOk = false;
                return;
            }
            Dictionary<string, object> d = st == 200 ? Json.Parse(r) : null;
            if (d == null) { lock (gate) serverOk = false; return; }
            lock (gate) { state = d; serverOk = true; receivedMs = clock.ElapsedMilliseconds; }
            RunCommands(d);
        }

        void RunCommands(Dictionary<string, object> d)
        {
            object[] list = Json.Get(d, "commands") as object[];
            if (list == null) return;
            foreach (object o in list)
            {
                Dictionary<string, object> c = o as Dictionary<string, object>;
                if (c == null) continue;
                long id = Convert.ToInt64(c["id"]);
                string type = Convert.ToString(c["type"]);
                string payload = Convert.ToString(Json.Get(c, "payload"));
                if (handled.Add(id))
                {
                    Log.Write("command " + type);
                    if (type == "restart") Win.Run("shutdown", "/r /t 5 /f");
                    else if (type == "shutdown") Win.Run("shutdown", "/s /t 5 /f");
                    else if (type == "message") lock (gate) { message = payload; messageId = id; }
                }
                int st;
                Http.Send("POST", cfg.Server + "/api/agent/command-result",
                    Json.Write(new Dictionary<string, object> { { "id", id }, { "result", "done" } }), token, 3000, out st);
            }
        }

        bool IsExempt(string user)
        {
            foreach (string e in cfg.Exempt) if (string.Equals(e, user, StringComparison.OrdinalIgnoreCase)) return true;
            return false;
        }

        // If the lock screen has been killed while the PC should be locked, sign the customer out.
        void Watchdog()
        {
            string user = Win.ConsoleUser();
            long now = clock.ElapsedMilliseconds;
            if (user == null) { userSinceMs = -1; return; }
            if (userSinceMs < 0) userSinceMs = now;
            if (IsExempt(user) || !(bool)Snapshot()["locked"]) return;
            long lastUi; lock (gate) lastUi = lastUiMs;
            if (now - Math.Max(userSinceMs, lastUi) > WatchdogSeconds * 1000L)
            {
                Log.Write("lock screen missing while locked; signing out " + user);
                Win.LogoffConsole();
                userSinceMs = -1;
                lock (gate) lastUiMs = now;
            }
        }

        /// What the lock screen needs. Counts down locally between heartbeats and never invents time.
        public Dictionary<string, object> Snapshot()
        {
            lock (gate)
            {
                Dictionary<string, object> o = new Dictionary<string, object>();
                bool locked = true;
                object left = null;
                string status = "offline";
                if (state != null)
                {
                    locked = Convert.ToBoolean(Json.Get(state, "locked"));
                    status = Convert.ToString(Json.Get(state, "status"));
                    object sl = Json.Get(state, "seconds_left");
                    if (sl != null)
                    {
                        long elapsed = (clock.ElapsedMilliseconds - receivedMs) / 1000;
                        long remaining = Math.Max(0, Convert.ToInt64(sl) - elapsed);
                        left = remaining;
                        if (remaining <= 0) { locked = true; status = "available"; }
                    }
                    foreach (string k in new string[] { "pc", "shop", "amount_due", "mpesa", "rates" })
                        o[k] = Json.Get(state, k);
                }
                o["locked"] = locked;
                o["status"] = status;
                o["seconds_left"] = left;
                o["server_ok"] = serverOk;
                o["message"] = message;
                o["message_id"] = messageId;
                o["exempt_users"] = cfg.Exempt.ToArray();
                return o;
            }
        }

        // ---- local endpoint for the lock screen (127.0.0.1 only) ----

        void ServeLocal()
        {
            try
            {
                listener = new HttpListener();
                listener.Prefixes.Add("http://127.0.0.1:" + cfg.Port + "/");
                listener.Start();
            }
            catch (Exception e) { Log.Write("cannot open local port " + cfg.Port + ": " + e.Message); return; }
            while (!stopping)
            {
                HttpListenerContext ctx;
                try { ctx = listener.GetContext(); } catch { if (stopping) break; continue; }
                ThreadPool.QueueUserWorkItem(delegate { Handle(ctx); });
            }
        }

        void Handle(HttpListenerContext ctx)
        {
            string path = ctx.Request.Url.AbsolutePath;
            string resp = "{\"error\":\"not found\"}";
            int code = 404;
            try
            {
                if (ctx.Request.HttpMethod == "GET" && path == "/state")
                {
                    lock (gate) lastUiMs = clock.ElapsedMilliseconds;
                    resp = Json.Write(Snapshot());
                    code = 200;
                }
                else if (ctx.Request.HttpMethod == "POST" && (path == "/login" || path == "/topup")
                         && (ctx.Request.ContentType ?? "").StartsWith("application/json", StringComparison.OrdinalIgnoreCase))
                {
                    string body;
                    using (StreamReader sr = new StreamReader(ctx.Request.InputStream, Encoding.UTF8)) body = sr.ReadToEnd();
                    resp = Forward("/api/agent/" + path.Substring(1), body);
                    code = 200;
                    refresh.Set();
                }
            }
            catch (Exception e) { Log.Write("local request: " + e.Message); code = 500; resp = "{\"error\":\"failed\"}"; }
            try
            {
                byte[] b = Encoding.UTF8.GetBytes(resp);
                ctx.Response.StatusCode = code;
                ctx.Response.ContentType = "application/json";
                ctx.Response.OutputStream.Write(b, 0, b.Length);
                ctx.Response.Close();
            }
            catch { }
        }

        string Forward(string path, string body)
        {
            string offline = "{\"ok\":false,\"message\":\"Cannot reach the counter computer. Ask the attendant.\"}";
            if (token == null) return offline;
            int st;
            string r = Http.Send("POST", cfg.Server + path, body, token, 30000, out st);
            return st == 200 && r != null ? r : offline;
        }
    }

    class AgentService : ServiceBase
    {
        Core core;
        public AgentService() { ServiceName = "CyberAgent"; CanStop = true; }
        protected override void OnStart(string[] args)
        {
            core = new Core(Config.Load());
            core.Start();
        }
        protected override void OnStop() { if (core != null) core.Stop(); }
    }

    // ---------------------------------------------------------------- lock screen

    static class KeyBlock
    {
        delegate IntPtr Proc(int code, IntPtr w, IntPtr l);
        [DllImport("user32.dll")] static extern IntPtr SetWindowsHookEx(int id, Proc fn, IntPtr mod, uint thread);
        [DllImport("user32.dll")] static extern IntPtr CallNextHookEx(IntPtr hook, int code, IntPtr w, IntPtr l);
        [DllImport("user32.dll")] static extern short GetAsyncKeyState(int vk);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] static extern IntPtr GetModuleHandle(string name);

        static readonly Proc proc = Callback;   // kept in a field so it is not garbage collected
        static IntPtr hook = IntPtr.Zero;
        public static volatile bool Active;

        public static void Install()
        {
            if (hook != IntPtr.Zero || !Win.IsWindows) return;
            hook = SetWindowsHookEx(13, proc, GetModuleHandle(null), 0);
        }

        static IntPtr Callback(int code, IntPtr w, IntPtr l)
        {
            if (code >= 0 && Active)
            {
                int vk = Marshal.ReadInt32(l);
                bool alt = (Marshal.ReadInt32(l, 8) & 0x20) != 0;
                bool ctrl = (GetAsyncKeyState(0x11) & 0x8000) != 0;
                bool win = vk == 0x5B || vk == 0x5C || vk == 0x5D;
                if (win || (alt && (vk == 0x09 || vk == 0x1B || vk == 0x73)) || (ctrl && vk == 0x1B)) return (IntPtr)1;
            }
            return CallNextHookEx(hook, code, w, l);
        }
    }

    class LockForm : Form
    {
        public Label Heading = new Label(), PcName = new Label(), Status = new Label(), Prices = new Label(), Result = new Label();
        public TextBox Voucher = new TextBox(), Phone = new TextBox();
        public Button Go = new Button(), Pay = new Button();
        public ComboBox Bundle = new ComboBox();
        public Panel Card = new Panel();
        public bool AllowClose;

        public LockForm()
        {
            FormBorderStyle = FormBorderStyle.None;
            StartPosition = FormStartPosition.Manual;
            Bounds = Screen.PrimaryScreen.Bounds;
            TopMost = true;
            ShowInTaskbar = false;
            BackColor = Color.FromArgb(16, 32, 28);
            KeyPreview = true;

            Card.Size = new Size(520, 560);
            Card.BackColor = Color.White;
            Card.Location = new Point((Width - 520) / 2, Math.Max(10, (Height - 560) / 2));
            Controls.Add(Card);

            Font big = new Font("Segoe UI", 22, FontStyle.Bold), mid = new Font("Segoe UI", 12), small = new Font("Segoe UI", 10);
            Add(Heading, 20, 16, 480, 44, big);
            Add(PcName, 20, 64, 480, 28, mid);
            Add(Status, 20, 96, 480, 50, mid);
            Add(Prices, 20, 150, 480, 130, small);

            Label l1 = new Label(); l1.Text = "Have a voucher? Enter the code:";
            Add(l1, 20, 290, 480, 24, small);
            Voucher.CharacterCasing = CharacterCasing.Upper; Voucher.MaxLength = 12;
            Add(Voucher, 20, 316, 330, 32, mid);
            Go.Text = "Start";
            Add(Go, 360, 314, 140, 36, mid);

            Bundle.DropDownStyle = ComboBoxStyle.DropDownList;
            Add(Bundle, 20, 380, 480, 32, small);
            Phone.Text = "";
            Add(Phone, 20, 420, 330, 32, mid);
            Pay.Text = "Pay with M-Pesa";
            Add(Pay, 360, 418, 140, 36, small);
            Add(Result, 20, 470, 480, 70, small);
            Result.ForeColor = Color.FromArgb(160, 40, 40);
            Heading.ForeColor = Color.FromArgb(11, 110, 79);

            FormClosing += delegate (object s, FormClosingEventArgs e) { if (!AllowClose) e.Cancel = true; };
            AcceptButton = Go;
        }

        void Add(Control c, int x, int y, int w, int h, Font f)
        {
            c.Location = new Point(x, y); c.Size = new Size(w, h); c.Font = f;
            Card.Controls.Add(c);
        }
    }

    class HudForm : Form
    {
        public Label Line = new Label(), Note = new Label();
        long noteUntil;

        public HudForm()
        {
            FormBorderStyle = FormBorderStyle.None;
            StartPosition = FormStartPosition.Manual;
            Size = new Size(250, 74);
            Rectangle wa = Screen.PrimaryScreen.WorkingArea;
            Location = new Point(wa.Right - Width - 12, wa.Top + 8);
            TopMost = true;
            ShowInTaskbar = false;
            BackColor = Color.FromArgb(16, 32, 28);
            Opacity = 0.92;
            Line.ForeColor = Color.White; Line.Font = new Font("Segoe UI", 15, FontStyle.Bold);
            Line.Location = new Point(10, 6); Line.Size = new Size(230, 32);
            Note.ForeColor = Color.Gold; Note.Font = new Font("Segoe UI", 9);
            Note.Location = new Point(10, 42); Note.Size = new Size(230, 26);
            Controls.Add(Line); Controls.Add(Note);
            FormClosing += delegate (object s, FormClosingEventArgs e) { e.Cancel = true; };
        }

        protected override bool ShowWithoutActivation { get { return true; } }
        protected override CreateParams CreateParams
        {
            get { CreateParams p = base.CreateParams; p.ExStyle |= 0x08000000 | 0x80; return p; } // no-activate, tool window
        }

        public void Flash(string text)
        {
            Note.Text = text;
            noteUntil = Environment.TickCount + 10000;
        }

        public void Expire()
        {
            if (Note.Text != "" && Environment.TickCount - noteUntil > 0) Note.Text = "";
        }
    }

    class UiContext : ApplicationContext
    {
        readonly string baseUrl;
        readonly LockForm main = new LockForm();
        readonly HudForm hud = new HudForm();
        readonly List<Form> shades = new List<Form>();
        readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer();
        volatile bool fetching, busy;
        bool wasLocked = true, warned5, warned1;
        long lastMessageId;
        string lastRates = "";

        public UiContext(int port)
        {
            baseUrl = "http://127.0.0.1:" + port;
            foreach (Screen s in Screen.AllScreens)
            {
                if (s.Primary) continue;
                Form f = new Form();
                f.FormBorderStyle = FormBorderStyle.None; f.StartPosition = FormStartPosition.Manual;
                f.Bounds = s.Bounds; f.TopMost = true; f.ShowInTaskbar = false; f.BackColor = Color.FromArgb(16, 32, 28);
                f.FormClosing += delegate (object o, FormClosingEventArgs e) { e.Cancel = true; };
                shades.Add(f);
            }
            IntPtr h1 = main.Handle, h2 = hud.Handle; // create handles so BeginInvoke works
            main.Go.Click += delegate { Act("/login", "{\"voucher\":" + Json.Write(main.Voucher.Text) + "}"); };
            main.Pay.Click += delegate
            {
                RateItem r = main.Bundle.SelectedItem as RateItem;
                if (r == null) return;
                Act("/topup", "{\"rate_id\":" + r.Id + ",\"phone\":" + Json.Write(main.Phone.Text) + "}");
            };
            KeyBlock.Install();
            ShowLock();
            timer.Interval = 1000;
            timer.Tick += delegate { Poll(); };
            timer.Start();
            Poll();
        }

        class RateItem
        {
            public int Id; public string Label;
            public override string ToString() { return Label; }
        }

        void ShowLock()
        {
            KeyBlock.Active = true;
            hud.Hide();
            foreach (Form f in shades) if (!f.Visible) f.Show();
            if (!main.Visible) { main.Show(); main.Activate(); main.Voucher.Focus(); }
            else if (!main.ContainsFocus) main.Activate();
        }

        void ShowHud()
        {
            KeyBlock.Active = false;
            main.Hide();
            foreach (Form f in shades) f.Hide();
            if (!hud.Visible) hud.Show();
        }

        void Poll()
        {
            if (fetching) return;
            fetching = true;
            ThreadPool.QueueUserWorkItem(delegate
            {
                int st;
                string r = Http.Send("GET", baseUrl + "/state", null, null, 2000, out st);
                Dictionary<string, object> d = st == 200 ? Json.Parse(r) : null;
                fetching = false;
                try { main.BeginInvoke(new Action(delegate { Apply(d); })); } catch { }
            });
        }

        void Act(string path, string body)
        {
            if (busy) return;
            busy = true;
            main.Go.Enabled = main.Pay.Enabled = false;
            main.Result.ForeColor = Color.DimGray; main.Result.Text = "Please wait...";
            ThreadPool.QueueUserWorkItem(delegate
            {
                int st;
                string r = Http.Send("POST", baseUrl + path, body, null, 35000, out st);
                Dictionary<string, object> d = st == 200 ? Json.Parse(r) : null;
                string msg = d == null ? "Something went wrong. Ask the attendant." : Convert.ToString(Json.Get(d, "message"));
                bool ok = d != null && Json.Get(d, "ok") is bool && (bool)Json.Get(d, "ok");
                busy = false;
                try
                {
                    main.BeginInvoke(new Action(delegate
                    {
                        main.Go.Enabled = main.Pay.Enabled = true;
                        main.Result.ForeColor = ok ? Color.FromArgb(11, 110, 79) : Color.FromArgb(160, 40, 40);
                        main.Result.Text = msg;
                        if (ok && path == "/login") main.Voucher.Text = "";
                    }));
                }
                catch { }
            });
        }

        static string Clock(long seconds)
        {
            return string.Format("{0}:{1:00}:{2:00}", seconds / 3600, (seconds % 3600) / 60, seconds % 60);
        }

        void Apply(Dictionary<string, object> d)
        {
            if (d == null)
            {   // the agent service is not answering: stay locked
                main.Status.Text = "Waiting for the cafe system to start...";
                ShowLock();
                return;
            }
            object[] exempt = Json.Get(d, "exempt_users") as object[];
            if (exempt != null)
                foreach (object e in exempt)
                    if (string.Equals(Convert.ToString(e), Environment.UserName, StringComparison.OrdinalIgnoreCase)) { ExitThread(); return; }

            bool locked = Convert.ToBoolean(Json.Get(d, "locked"));
            string status = Convert.ToString(Json.Get(d, "status"));
            object left = Json.Get(d, "seconds_left");
            main.Heading.Text = Convert.ToString(Json.Get(d, "shop"));
            main.PcName.Text = Convert.ToString(Json.Get(d, "pc"));

            long msgId = Convert.ToInt64(Json.Get(d, "message_id") ?? 0);
            string msg = Convert.ToString(Json.Get(d, "message"));
            if (msgId != lastMessageId)
            {
                lastMessageId = msgId;
                if (msg != "") hud.Flash(msg);
                if (msg != "") BeginInvoke(delegate { MessageBox.Show(locked ? (IWin32Window)main : hud, msg, main.Heading.Text, MessageBoxButtons.OK, MessageBoxIcon.Information); });
            }

            if (locked)
            {
                if (!wasLocked) { main.Result.Text = ""; main.Voucher.Text = ""; }
                wasLocked = true; warned5 = warned1 = false;
                if (status == "paused") main.Status.Text = "This session is paused. Please see the attendant.";
                else if (status == "offline") main.Status.Text = "Cannot reach the counter computer.";
                else main.Status.Text = "This computer is available. Buy time at the counter, or enter a voucher code.";
                FillRates(d);
                ShowLock();
                return;
            }

            wasLocked = false;
            bool ok = d.ContainsKey("server_ok") && Json.Get(d, "server_ok") is bool && (bool)Json.Get(d, "server_ok");
            if (left != null)
            {
                long s = Convert.ToInt64(left);
                hud.Line.Text = Clock(s) + " left";
                hud.Line.ForeColor = s <= 60 ? Color.Tomato : (s <= 300 ? Color.Gold : Color.White);
                if (s > 300) { warned5 = warned1 = false; }
                if (s <= 300 && !warned5) { warned5 = true; System.Media.SystemSounds.Exclamation.Play(); hud.Flash("5 minutes left. Save your work."); }
                if (s <= 60 && !warned1) { warned1 = true; System.Media.SystemSounds.Hand.Play(); hud.Flash("1 minute left! Save your work now."); }
            }
            else
            {
                hud.Line.Text = "Pay later: KSh " + string.Format("{0:0.00}", Convert.ToDouble(Json.Get(d, "amount_due") ?? 0));
                hud.Line.ForeColor = Color.White;
            }
            if (!ok && hud.Note.Text == "") hud.Note.Text = "Counter offline: timer continues";
            hud.Expire();
            ShowHud();
        }

        void FillRates(Dictionary<string, object> d)
        {
            object[] rates = Json.Get(d, "rates") as object[];
            bool mpesa = Json.Get(d, "mpesa") is bool && (bool)Json.Get(d, "mpesa");
            main.Bundle.Visible = main.Phone.Visible = main.Pay.Visible = mpesa;
            string key = Json.Write(rates) + mpesa;
            if (key == lastRates) return;
            lastRates = key;
            main.Bundle.Items.Clear();
            StringBuilder sb = new StringBuilder("Prices:\r\n");
            if (rates != null)
                foreach (object o in rates)
                {
                    Dictionary<string, object> r = (Dictionary<string, object>)o;
                    string label = Convert.ToString(r["label"]);
                    sb.AppendLine(label);
                    main.Bundle.Items.Add(new RateItem { Id = Convert.ToInt32(r["id"]), Label = label });
                }
            main.Prices.Text = sb.ToString();
            if (main.Bundle.Items.Count > 0) main.Bundle.SelectedIndex = 0;
        }

        void BeginInvoke(Action a) { try { main.BeginInvoke(a); } catch { } }
    }

    static class Program
    {
        [STAThread]
        static int Main(string[] args)
        {
            string mode = args.Length > 0 ? args[0].ToLowerInvariant() : "";
            try
            {
                if (mode == "service") { ServiceBase.Run(new AgentService()); return 0; }
                if (mode == "console")
                {
                    Log.ToConsole = true;
                    Core c = new Core(Config.Load());
                    c.Start();
                    Console.WriteLine("Running. Press Enter to stop.");
                    Console.ReadLine();
                    c.Stop();
                    return 0;
                }
                if (mode == "ui")
                {
                    bool created;
                    using (Mutex m = new Mutex(true, @"Local\CyberAgentUI", out created))
                    {
                        if (!created) return 0;
                        int port = args.Length > 1 ? int.Parse(args[1]) : 47800;
                        Application.EnableVisualStyles();
                        Application.SetCompatibleTextRenderingDefault(false);
                        Application.Run(new UiContext(port));
                    }
                    return 0;
                }
            }
            catch (Exception e) { Log.Write("fatal: " + e); return 1; }
            Console.WriteLine("Usage: CyberAgent.exe service | ui [port] | console");
            return 2;
        }
    }
}
