"""HRBD ERP packing recording service.

Runs on a PC inside the warehouse, next to the cameras. Records every packing
camera into a rolling buffer on its own disk, and when the ERP says a packing
happened, cuts that packing's video and photographs from the buffer and sends
them to the ERP over HTTPS. The cameras are only ever reached on the local
network; nothing listens for connections from outside.
"""

__version__ = "1.0.0"
