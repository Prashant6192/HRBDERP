# Running the service on Windows (NSSM)

1. Install Python 3.11+ (tick "Add to PATH") and FFmpeg (e.g. the "release full" build from gyan.dev, unzip to `C:\ffmpeg`).
2. Copy the `packing-agent` folder to `C:\PackingAgent\app` and, in PowerShell:

    ```powershell
    cd C:\PackingAgent\app
    py -m venv .venv
    .\.venv\Scripts\pip install -r requirements.txt
    ```

3. Copy `packing-agent.example.yaml` to `C:\PackingAgent\packing-agent.yaml`, set `data_dir: D:\PackingAgent\data`,
   `ffmpeg: C:\ffmpeg\bin\ffmpeg.exe`, `ffprobe: C:\ffmpeg\bin\ffprobe.exe`, `agent_key_file: C:\PackingAgent\key.txt`.
   Put the key in `key.txt` and limit that file to Administrators and the service account (right-click > Properties > Security).
4. Check: `.\.venv\Scripts\python -m packing_agent -c C:\PackingAgent\packing-agent.yaml --check --probe`
5. Install as a service with NSSM (nssm.cc):

    ```powershell
    nssm install PackingAgent C:\PackingAgent\app\.venv\Scripts\python.exe "-m packing_agent -c C:\PackingAgent\packing-agent.yaml"
    nssm set PackingAgent AppDirectory C:\PackingAgent\app
    nssm set PackingAgent AppStopMethodConsole 20000
    nssm set PackingAgent AppExit Default Restart
    nssm set PackingAgent AppRestartDelay 5000
    nssm set PackingAgent Start SERVICE_AUTO_START
    nssm set PackingAgent AppStdout C:\PackingAgent\logs\service.log
    nssm set PackingAgent AppStderr C:\PackingAgent\logs\service.log
    nssm start PackingAgent
    ```

6. Power options: never sleep, never turn off disks. Windows Update: set active hours to the packing shift so it
   does not restart mid-shift. Time: `w32tm /query /status` must show a sync source (see HARDWARE.md).
