package main

import (
	"encoding/binary"
	"encoding/json"
	"errors"
	"io"
	"os"
)

// setupMagic ends the setup details CloudOne appends to a per-company installer.
// Layout: [program][JSON][JSON length, uint32 little-endian][setupMagic].
// Must match app/Services/Vsdc/VsdcBridgeInstaller.php.
const setupMagic = "CVBSETUP"

// SetupData is what a per-company installer carries, so the person installing it
// doesn't have to type the server address or a code.
type SetupData struct {
	ServerURL string `json:"server_url"`
	Code      string `json:"code"`
	Company   string `json:"company"`
}

// ReadSetupData reads the setup details appended to the program file, if any.
func ReadSetupData(path string) (SetupData, bool) {
	f, err := os.Open(path)
	if err != nil {
		return SetupData{}, false
	}
	defer f.Close()
	data, err := readTrailer(f)
	if err != nil {
		return SetupData{}, false
	}
	var sd SetupData
	if json.Unmarshal(data, &sd) != nil || sd.ServerURL == "" {
		return SetupData{}, false
	}
	return sd, true
}

func readTrailer(f io.ReadSeeker) ([]byte, error) {
	end, err := f.Seek(0, io.SeekEnd)
	if err != nil {
		return nil, err
	}
	footer := int64(4 + len(setupMagic))
	if end < footer {
		return nil, errors.New("no setup data")
	}
	buf := make([]byte, footer)
	if _, err := f.Seek(end-footer, io.SeekStart); err != nil {
		return nil, err
	}
	if _, err := io.ReadFull(f, buf); err != nil {
		return nil, err
	}
	if string(buf[4:]) != setupMagic {
		return nil, errors.New("no setup data")
	}
	size := int64(binary.LittleEndian.Uint32(buf[:4]))
	if size <= 0 || size > 64*1024 || size > end-footer {
		return nil, errors.New("bad setup data")
	}
	data := make([]byte, size)
	if _, err := f.Seek(end-footer-size, io.SeekStart); err != nil {
		return nil, err
	}
	if _, err := io.ReadFull(f, data); err != nil {
		return nil, err
	}
	return data, nil
}
