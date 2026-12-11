import cv2, numpy as np
LOG_POLYS = [
    [(615,682),(628,645),(660,632),(812,570),(836,578),(848,610),(842,645),(692,718),(645,718),(620,705)],
    [(760,692),(768,662),(792,652),(895,624),(912,636),(918,672),(910,708),(800,718),(768,712)],
    [(850,592),(866,574),(890,576),(1032,638),(1046,670),(1040,705),(1010,718),(980,710),(945,690),(866,632),(852,612)],
]
def log_mask(im):
    lum = im.astype(np.float32) @ np.array([0.114, 0.587, 0.299], np.float32)
    poly = np.zeros(lum.shape, np.uint8)
    for p in LOG_POLYS:
        cv2.fillPoly(poly, [np.array(p, np.int32)], 1)
    dark = ((lum < 125) & (poly > 0)).astype(np.uint8)
    k = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (11, 11))
    m = cv2.morphologyEx(dark, cv2.MORPH_CLOSE, k)
    m = cv2.morphologyEx(m, cv2.MORPH_OPEN, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (7, 7)))
    return m & poly
if __name__ == "__main__":
    im = cv2.imread('reference.png')
    m = log_mask(im)
    vis = im.astype(np.float32); vis[m > 0] = vis[m > 0] * 0.3 + np.array([255, 0, 0]) * 0.7
    cv2.imwrite('out/masks.png', vis[380:780, 530:1130].astype(np.uint8))
