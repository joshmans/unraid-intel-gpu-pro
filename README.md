# Intel GPU Pro

An Unraid plugin for Intel GPUs, both Arc cards and the graphics built into a CPU.

- **Live readings** in **Settings > Utilities > Intel GPU Pro**: how busy each engine is (Render/3D, Video, VideoEnhance, Blitter, Compute), the clock, temperature, fan, power, and the PCIe link.
- **A Dashboard tile** with GPU, Video, temperature and power rings and the biggest users of the GPU. With more than one Intel GPU, **Show every Intel GPU** shows each of them, on the tile and on the plugin's page. It can replace the Intel part of the GPU Statistics plugin.
- **Who is using the GPU**: each process with the GPU open, grouped by Docker container (or "server" for programs outside Docker), with its load per engine and its GPU memory.
- **Docker helper**: lists your Plex, Jellyfin, Emby, Tdarr, Frigate, Immich and similar containers, says what to switch on inside each one, and adds `/dev/dri` to its template in one click. The template is backed up first and Undo puts it back. You press Apply in the Docker tab yourself.
- **Includes `intel_gpu_top`**, so this plugin does not need the separate Intel GPU TOP plugin. It lives in the plugin's own folder, and nothing is added to `/usr/bin` unless you turn on the setting that shares it with other plugins.
- **At boot** it loads the Intel graphics driver if nothing has (naming newer GPUs to the driver with `force_probe`) and makes the GPU's device files usable by containers that do not run as root. Each can be switched off.

Works on Unraid 7.2 and newer, with the `i915` and `xe` drivers.

## Install

**Plugins > Install Plugin**, paste:

```
https://raw.githubusercontent.com/joshmans/unraid-intel-gpu-pro/main/intel-gpu-pro.plg
```

The Intel GPU TOP plugin can stay installed. **Keep it if you use GPU Statistics for your Intel GPU** (or anything else that runs `intel_gpu_top` by name): the copy in this plugin sits in its own folder, so other plugins cannot find it, and GPU Statistics shows "Vendor utility not found" without one. If you would rather remove it, turn on **Let other plugins use intel_gpu_top** in this plugin's settings afterwards. That adds a `/usr/bin/intel_gpu_top` link to the bundled copy, only when nothing else is there. If nothing else needs the command, leave the setting off. Turn off the two boot options in the settings first if you would rather keep another plugin doing that job.

## How it reads the GPU

Nothing runs in the background. While a page that shows the readings is open, it asks for a reading every few seconds (you choose how often). One reading is two one-second samples from `intel_gpu_top`, and people looking at once share it. Temperature, fan, clocks and the energy counter come straight from the kernel's files. Watts are worked out from the energy counter.

A process is matched to its container by PID namespace: a process in a container shares the namespace of the container's first process. Containers that use the host's PID namespace cannot be told apart from the server and are shown as "server".

## The bundled intel_gpu_top

`vendor/build-igt.sh` builds it from the upstream [igt-gpu-tools](https://gitlab.freedesktop.org/drm/igt-gpu-tools) release tarball (pinned by SHA-256) in a clean Debian container, and `build.sh` refuses to package a binary that does not match `vendor/intel_gpu_top.sha256`. igt-gpu-tools is MIT licensed; its licence text ships in the package under `LICENSES/`.

## Development

```
tests/run.sh        # needs only php-cli
./build.sh 2026.12.18
```

Releases are made by bumping the top heading of `CHANGELOG.md` in a pull request. The shared workflow in [joshmans/unraid-tools](https://github.com/joshmans/unraid-tools) tests, builds, publishes the release and stamps the `.plg`.

## Credit

The idea of a gauge page with a per-container GPU view and a one-click template helper comes from [AMD GPU Pro](https://github.com/techystreamer/amdgpu-pro) by techystreamer (MIT) for Radeon cards. This plugin is written from scratch for Intel.

## License

MIT. See `LICENSE`.
