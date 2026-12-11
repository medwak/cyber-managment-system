#!/bin/sh
# Linux/mono build (for testing). On Windows use build.cmd.
set -e
cd "$(dirname "$0")"
mcs -langversion:5 -target:exe -out:CyberAgent.exe -r:System.ServiceProcess.dll -r:System.Windows.Forms.dll \
    -r:System.Drawing.dll -r:System.Web.Extensions.dll -r:System.Core.dll CyberAgent.cs
echo built CyberAgent.exe
