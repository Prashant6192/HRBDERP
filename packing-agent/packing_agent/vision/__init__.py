"""The optional visual check.

It runs after the barcode check and can only ever *hold* a parcel for a
person: it reports `discrepancy` when it saw something wrong, `needs_review`
when it could not be sure (blocked view, low confidence, product not seen),
and `passed` only when every expected product was positively seen with
confidence at or above the threshold. The ERP applies the same threshold
again and never lets a low-confidence pass through.

Heavy libraries (OpenCV, numpy, zxing-cpp, ultralytics) are imported only
here, so the recorder runs on a PC without them.
"""
