package main

import "syscall"

// Load the private key first, then shed privileges before accepting connections.
// The dedicated numeric account has no password, login shell or writable home.
func restrictPrivileges() error {
	if err := syscall.Setgroups([]int{}); err != nil {
		return err
	}
	if err := syscall.Setgid(49183); err != nil {
		return err
	}
	return syscall.Setuid(49183)
}
